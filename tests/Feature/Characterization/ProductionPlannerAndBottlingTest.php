<?php

use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Models\BatchOutput;
use App\Models\Bottle;
use App\Models\Order;
use App\Models\Variant;
use App\Services\Production\ProductionPlan;
use App\Services\Production\ProductionPlanner;
use Carbon\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-11-12 10:00:00');

    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');
});

/**
 * A paid (unless overridden), unshipped order for the given variant quantities.
 *
 * @param  array<int, int>  $quantities  variant id => units
 * @param  array<string, mixed>  $attributes
 */
function openOrder(string $number, array $quantities, array $attributes = []): Order
{
    $order = Order::create([
        'billbee_id' => 'BB-'.$number,
        'order_number' => $number,
        'date' => now(),
        'paid_at' => now(),
        'shipped_at' => null,
        'total' => 10,
        'currency' => 'EUR',
        'status' => 3,
        ...$attributes,
    ]);

    foreach ($quantities as $variantId => $quantity) {
        $order->positions()->create([
            'variant_id' => $variantId,
            'billbee_id' => 'BBP-'.$number.'-'.$variantId,
            'quantity' => $quantity,
            'price' => 5,
            'tax_percent' => 7,
        ]);
    }

    return $order;
}

function sellingDaily(Variant $variant, float $averageDailySales): Variant
{
    forecastFor($variant->item_id, $averageDailySales);

    return $variant;
}

function productionPlan(int $roundUpTo = 0): ProductionPlan
{
    return new ProductionPlan(
        since: now()->subMonth(),
        extrapolateMonths: 2,
        extrapolateMaxSize: 100,
        roundUpTo: $roundUpTo,
    );
}

describe('production planner', function () {
    beforeEach(function () {
        // 0.5 units/day → 15/month → 30 projected over two months.
        $this->small = sellingDaily(productVariant('Blend A', [$this->materialA->id => 60, $this->materialB->id => 40], size: 100, stock: -3), 0.5);
        $this->large = sellingDaily(productVariant('Product A', [$this->materialA->id => 100], size: 500, stock: -3), 0.5);
    });

    it('plans the shortfall of negative stock and ignores variants in stock', function () {
        $empty = productVariant('Product B', [$this->materialB->id => 100], size: 500, stock: 0);
        $stocked = productVariant('Product C', [$this->materialB->id => 100], size: 500, stock: 8);
        openOrder('1001', [$this->large->id => 3, $empty->id => 1, $stocked->id => 2]);

        $plan = app(ProductionPlanner::class)->plan(productionPlan());

        expect($plan->keys()->all())->toBe([$this->large->id])
            ->and($plan->get($this->large->id))->toMatchArray([
                'variant_id' => $this->large->id,
                'variant_label' => 'Product A 500g',
                'stock' => -3,
                'min_needed_quantity' => 3,
                'order_references' => ['1001'],
            ]);
    });

    it('tops up small sizes with the projected sales', function () {
        openOrder('1001', [$this->small->id => 3]);

        expect(app(ProductionPlanner::class)->plan(productionPlan())->get($this->small->id)['min_needed_quantity'])
            ->toBe(30);
    });

    it('keeps the shortfall when it exceeds the projection', function () {
        $this->small->updateQuietly(['stock' => -40]);
        openOrder('1001', [$this->small->id => 40]);

        expect(app(ProductionPlanner::class)->plan(productionPlan())->get($this->small->id)['min_needed_quantity'])
            ->toBe(40);
    });

    it('rounds every quantity up to the batch multiple', function () {
        openOrder('1001', [$this->small->id => 3, $this->large->id => 3]);

        $plan = app(ProductionPlanner::class)->plan(productionPlan(roundUpTo: 25));

        expect($plan->get($this->small->id)['min_needed_quantity'])->toBe(50)
            ->and($plan->get($this->large->id)['min_needed_quantity'])->toBe(25)
            ->and(productionPlan(roundUpTo: 25)->round(25))->toBe(25)
            ->and(productionPlan()->round(7))->toBe(7);
    });

    it('works out the materials needed for the planned quantity', function () {
        openOrder('1001', [$this->small->id => 3]);

        expect(app(ProductionPlanner::class)->plan(productionPlan())->get($this->small->id)['per_variant_materials']->all())
            ->toEqual([$this->materialA->id => 1800.0, $this->materialB->id => 1200.0]);
    });

    it('only looks at paid, unshipped orders inside the window', function () {
        openOrder('unpaid', [$this->small->id => 3], ['paid_at' => null]);
        openOrder('shipped', [$this->small->id => 3], ['shipped_at' => now()]);
        Carbon::setTestNow('2026-09-01');
        openOrder('old', [$this->small->id => 3]);
        Carbon::setTestNow('2026-11-12 10:00:00');

        expect(app(ProductionPlanner::class)->plan(productionPlan()))->toBeEmpty();
    });

    it('lists every order and position behind a variant', function () {
        $first = openOrder('1001', [$this->large->id => 1]);
        $second = openOrder('1002', [$this->large->id => 2]);

        $row = app(ProductionPlanner::class)->plan(productionPlan())->get($this->large->id);

        expect($row['order_references'])->toBe(['1001', '1002'])
            ->and($row['original_positions'])->toBe([
                $first->positions->first()->id,
                $second->positions->first()->id,
            ]);
    });

    it('creates a production run with one output per planned row', function () {
        openOrder('1001', [$this->small->id => 3, $this->large->id => 3]);
        $planner = app(ProductionPlanner::class);

        $bottle = $planner->createBottle($planner->plan(productionPlan()), operatorUser());

        expect($bottle->user_id)->toBe(operatorUser()->id)
            ->and($bottle->note)->toBe('Auto bottle 2026-11-12 10:00')
            ->and($bottle->batches()->with('outputs')->get()->flatMap->outputs->pluck('quantity', 'variant_id')->all())->toEqual([
                $this->small->id => 30,
                $this->large->id => 3,
            ]);
    });
});

describe('production run finished state', function () {
    beforeEach(function () {
        $this->product = publishedProduct('Product D', [$this->materialA->id => 100]);
        $this->container = stockedContainer($this->materialA, 'D-1', 5000);
        $this->run = productionRun('2026-11-01');
        $variant = $this->product->variants->first();
        $this->first = postedBatch('2026-11-01', $this->product, [$variant->id => 1], [$this->container->id => 100], $this->run);
        $this->second = postedBatch('2026-11-01', $this->product, [$variant->id => 2], [$this->container->id => 200], $this->run);
    });

    it('is finished when every output reached the sales system', function () {
        BatchOutput::query()->update(['uploaded_to_external' => true]);

        expect($this->run->fresh()->finished())->toBeTrue();
    });

    it('is not finished while any output is still to upload', function () {
        $this->first->outputs()->first()->update(['uploaded_to_external' => true]);

        expect($this->run->fresh()->finished())->toBeFalse();
    });

    it('is not finished while a batch is still open', function () {
        BatchOutput::query()->update(['uploaded_to_external' => true]);
        app(CreateProductionBatch::class)->execute($this->run, $this->product, [new BatchOutputInput($this->product->variants->first()->id, 1)]);

        expect($this->run->fresh()->finished())->toBeFalse();
    });

    it('counts a run without batches as finished', function () {
        expect(Bottle::create(['user_id' => operatorUser()->id, 'date' => now()])->finished())->toBeTrue();
    });
});

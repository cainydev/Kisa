<?php

use App\Livewire\Recipe;
use App\Models\Bottle;
use App\Models\BottlePosition;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\Variant;
use App\Services\Production\ProductionPlan;
use App\Services\Production\ProductionPlanner;
use App\Support\Stats\VariantStats;
use Carbon\Carbon;
use Livewire\Livewire;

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
    $variant->stats = new VariantStats(averageDailySales: $averageDailySales);
    $variant->saveQuietly();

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

    it('works out the herbs needed for the planned quantity', function () {
        openOrder('1001', [$this->small->id => 3]);

        expect(app(ProductionPlanner::class)->plan(productionPlan())->get($this->small->id)['per_variant_herbs']->all())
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

    it('creates a bottling with one position per planned row', function () {
        openOrder('1001', [$this->small->id => 3, $this->large->id => 3]);
        $planner = app(ProductionPlanner::class);

        $bottle = $planner->createBottle($planner->plan(productionPlan()), operatorUser());

        expect($bottle->user_id)->toBe(operatorUser()->id)
            ->and($bottle->note)->toBe('Auto bottle 2026-11-12 10:00')
            ->and($bottle->positions()->pluck('count', 'variant_id')->all())->toEqual([
                $this->small->id => 30,
                $this->large->id => 3,
            ]);
    });
});

describe('bottle finished state', function () {
    beforeEach(function () {
        $variant = productVariant('Product A', [$this->materialA->id => 100]);
        $this->bottle = bottleFrom($variant, 1, '2026-11-01', [])->bottle;
        BottlePosition::create(['bottle_id' => $this->bottle->id, 'variant_id' => $variant->id, 'count' => 2]);
    });

    it('is finished when every position is uploaded', function () {
        $this->bottle->positions()->update(['uploaded' => true]);

        expect($this->bottle->fresh()->finished())->toBeTrue();
    });

    it('is not finished while any position is still to upload', function () {
        $this->bottle->positions()->first()->update(['uploaded' => true]);

        expect($this->bottle->fresh()->finished())->toBeFalse();
    });

    it('counts a bottling without positions as finished', function () {
        expect(Bottle::create(['user_id' => operatorUser()->id, 'date' => now()])->finished())->toBeTrue();
    });
});

describe('recipe bag selection', function () {
    beforeEach(function () {
        // Material A has the larger share, so the component focuses it on mount.
        $variant = productVariant('Blend A', [$this->materialA->id => 60, $this->materialB->id => 40]);
        $first = bottleFrom($variant, 2, '2026-11-01', []);
        $second = BottlePosition::create(['bottle_id' => $first->bottle_id, 'variant_id' => $variant->id, 'count' => 3]);

        $this->positions = BottlePosition::whereKey([$first->id, $second->id])->get();
        $this->materialBBag = containerOf($this->materialB, 1000);
        $this->otherMaterialBBag = containerOf($this->materialB, 1000);
    });

    it('focuses the herb with the largest share on mount', function () {
        Livewire::test(Recipe::class, ['positions' => $this->positions])
            ->assertSet('herb', $this->materialA->id)
            ->assertSet('bags', [$this->materialA->id => null, $this->materialB->id => null]);
    });

    it('links the selected bag for the passed herb, not the focused one', function () {
        Livewire::test(Recipe::class, ['positions' => $this->positions])
            ->call('select', $this->materialB->id, $this->materialBBag->id)
            ->assertSet('herb', $this->materialA->id)
            ->assertSet("bags.{$this->materialB->id}", $this->materialBBag->id);

        expect(Ingredient::where('herb_id', $this->materialA->id)->count())->toBe(0)
            ->and(Ingredient::where('herb_id', $this->materialB->id)->orderBy('bottle_position_id')->get()->map->only('bag_id', 'amount')->all())
            ->toBe([
                ['bag_id' => $this->materialBBag->id, 'amount' => 80.0],
                ['bag_id' => $this->materialBBag->id, 'amount' => 120.0],
            ]);
    });

    it('replaces the bag when another one is selected', function () {
        Livewire::test(Recipe::class, ['positions' => $this->positions])
            ->call('select', $this->materialB->id, $this->materialBBag->id)
            ->call('select', $this->materialB->id, $this->otherMaterialBBag->id);

        expect(Ingredient::where('herb_id', $this->materialB->id)->pluck('bag_id')->unique()->all())
            ->toBe([$this->otherMaterialBBag->id]);
    });

    it('removes the ingredients when the selection is cleared', function () {
        Livewire::test(Recipe::class, ['positions' => $this->positions])
            ->call('select', $this->materialB->id, $this->materialBBag->id)
            ->call('select', $this->materialB->id, null);

        expect(Ingredient::count())->toBe(0);
    });

    it('leaves the ingredients alone when the same bag is selected again', function () {
        $component = Livewire::test(Recipe::class, ['positions' => $this->positions])
            ->call('select', $this->materialB->id, $this->materialBBag->id);
        $ids = Ingredient::pluck('id')->all();

        $component->call('select', $this->materialB->id, $this->materialBBag->id);

        expect(Ingredient::pluck('id')->all())->toBe($ids);
    });
});

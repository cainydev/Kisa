<?php

use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Models\Order;
use App\Models\Variant;
use App\Services\Production\ProductionPlan;
use App\Services\Production\ProductionPlanner;
use App\Services\Stats\OpenOrderReservations;
use App\Support\Stats\VariantStats;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow('2026-12-05 10:00:00');

    $this->material = materialNamed('Material A');
    // 100 g units of a single-material product, 500 g units of the same.
    $this->product = publishedProduct('Product A', [$this->material->id => 100], [100, 500]);
    [$this->small, $this->large] = $this->product->variants->sortBy('size')->values()->all();
    $this->run = productionRun('2026-12-05');
});

/**
 * Units of a variant in a batch with the given status; posted ones may
 * already be uploaded to Billbee.
 */
function unitsInBatch(Variant $variant, int $units, BatchStatus $status, bool $uploaded = false): ProductionBatch
{
    $batch = app(CreateProductionBatch::class)->execute(test()->run, test()->product, [new BatchOutputInput($variant->id, $units)]);

    DB::table('production_batches')->where('id', $batch->id)->update(['status' => $status->value]);
    DB::table('batch_outputs')->where('production_batch_id', $batch->id)->update(['uploaded_to_external' => $uploaded]);

    return $batch;
}

function soldOut(Variant $variant, int $stock): void
{
    $variant->updateQuietly(['stock' => $stock]);

    $order = Order::create([
        'billbee_id' => 'B-'.$variant->id,
        'order_number' => 'A-'.$variant->id,
        'date' => now(),
        'paid_at' => now(),
        'total' => 10,
        'currency' => 'EUR',
        'status' => 3,
    ]);
    $order->positions()->create(['variant_id' => $variant->id, 'billbee_id' => 'P-'.$variant->id, 'quantity' => -$stock, 'price' => 5, 'tax_percent' => 7]);
}

function plannedUnits(int $roundUpTo = 0): array
{
    return app(ProductionPlanner::class)
        ->plan(new ProductionPlan(since: now()->subMonth(), extrapolateMonths: 2, extrapolateMaxSize: 100, roundUpTo: $roundUpTo))
        ->map(fn (array $row): int => $row['min_needed_quantity'])
        ->all();
}

describe('planning with work in progress', function () {
    it('counts units not yet in Billbee against the shortfall', function () {
        soldOut($this->large, -10);
        unitsInBatch($this->large, 2, BatchStatus::Draft);
        unitsInBatch($this->large, 1, BatchStatus::Confirmed);
        unitsInBatch($this->large, 1, BatchStatus::InProgress);
        unitsInBatch($this->large, 3, BatchStatus::Posted);

        $plan = app(ProductionPlanner::class)->plan(new ProductionPlan(since: now()->subMonth(), extrapolateMonths: 2, extrapolateMaxSize: 100));

        expect($plan->get($this->large->id))->toMatchArray(['stock' => -10, 'in_flight' => 7, 'min_needed_quantity' => 3]);
    });

    it('ignores cancelled, reversed and already uploaded units', function () {
        soldOut($this->large, -10);
        unitsInBatch($this->large, 4, BatchStatus::Cancelled);
        unitsInBatch($this->large, 4, BatchStatus::Reversed);
        unitsInBatch($this->large, 4, BatchStatus::Posted, uploaded: true);

        expect(plannedUnits())->toBe([$this->large->id => 10]);
    });

    it('leaves out a variant whose shortfall is already covered', function () {
        soldOut($this->large, -5);
        unitsInBatch($this->large, 5, BatchStatus::Draft);

        expect(plannedUnits())->toBe([]);
    });

    it('lets units in progress count towards the sales buffer of small sizes', function () {
        // 0.5 units/day → 30 units projected over two months.
        $this->small->stats = new VariantStats(averageDailySales: 0.5);
        $this->small->saveQuietly();
        soldOut($this->small, -15);
        unitsInBatch($this->small, 10, BatchStatus::Draft);

        expect(plannedUnits())->toBe([$this->small->id => 20])
            ->and(plannedUnits(roundUpTo: 25))->toBe([$this->small->id => 25]);
    });

    it('plans as before when nothing is in progress', function () {
        $this->small->stats = new VariantStats(averageDailySales: 0.5);
        $this->small->saveQuietly();
        soldOut($this->small, -3);

        expect(plannedUnits())->toBe([$this->small->id => 30]);
    });
});

describe('reservations with work in progress', function () {
    function reservedGrams(): float
    {
        return app(OpenOrderReservations::class)->perHerb()->get(test()->material->id)?->grams ?? 0.0;
    }

    it('reserves the materials of every sold unit when nothing is produced yet', function () {
        soldOut($this->small, -10);

        expect(reservedGrams())->toBe(1000.0);
    });

    it('drops the units already produced, whose materials left the warehouse', function () {
        soldOut($this->small, -10);
        unitsInBatch($this->small, 4, BatchStatus::Posted);

        expect(reservedGrams())->toBe(600.0);
    });

    it('keeps units of unposted batches reserved, since their materials are still on the shelf', function () {
        soldOut($this->small, -10);
        unitsInBatch($this->small, 3, BatchStatus::Draft);
        unitsInBatch($this->small, 2, BatchStatus::Confirmed);

        expect(reservedGrams())->toBe(1000.0);
    });

    it('reserves nothing once produced units cover the shortfall', function () {
        soldOut($this->small, -4);
        unitsInBatch($this->small, 4, BatchStatus::Posted);

        expect(app(OpenOrderReservations::class)->perHerb())->toBeEmpty();
    });

    it('uses the published recipe over the legacy one', function () {
        $other = materialNamed('Material B');
        $this->product->herbs()->sync([$other->id => ['percentage' => 100]]);
        soldOut($this->small, -2);

        $reservations = app(OpenOrderReservations::class)->perHerb();

        expect($reservations->get($this->material->id)->grams)->toBe(200.0)
            ->and($reservations->has($other->id))->toBeFalse();
    });
});

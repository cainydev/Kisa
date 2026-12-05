<?php

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\BackfillHistoricalBatches;
use App\Domain\Production\Services\BatchLotNumberGenerator;
use App\Models\Bag;
use App\Models\Bottle;
use App\Models\BottlePosition;
use App\Models\Ingredient;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A legacy position as the old bottling screen left it, with its draws.
 *
 * @param  array<int, float>  $draws  container id => grams
 */
function legacyPosition(Bottle $run, Variant $variant, int $count, ?string $charge, array $draws = [], bool $uploaded = false): BottlePosition
{
    $position = BottlePosition::query()->createQuietly([
        'bottle_id' => $run->id,
        'variant_id' => $variant->id,
        'count' => $count,
        'charge' => $charge,
        'uploaded' => $uploaded,
    ]);

    foreach ($draws as $bagId => $grams) {
        Ingredient::query()->createQuietly([
            'bottle_position_id' => $position->id,
            'herb_id' => Bag::withTrashed()->find($bagId)->herb_id,
            'bag_id' => $bagId,
            'amount' => $grams,
        ]);
    }

    return $position;
}

function batchOfPosition(BottlePosition $position): ProductionBatch
{
    return ProductionBatch::query()
        ->whereHas('outputs', fn ($query) => $query->where('legacy_bottle_position_id', $position->id))
        ->with(['outputs', 'allocations'])
        ->sole();
}

beforeEach(function () {
    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');
    $this->blend = publishedProduct('Blend A', [$this->materialA->id => 60, $this->materialB->id => 40], [100, 250]);
    $this->single = publishedProduct('Product A', [$this->materialA->id => 100]);
    [$blend100, $blend250] = $this->blend->variants->sortBy('size')->values()->all();
    $single100 = $this->single->variants->first();

    $a1 = containerOf($this->materialA, 5000, ['charge' => 'A-1']);
    $a2 = containerOf($this->materialA, 5000, ['charge' => 'A-2']);
    $b1 = containerOf($this->materialB, 5000, ['charge' => 'B-1']);
    $this->containers = compact('a1', 'a2', 'b1');

    $this->run = productionRun('2026-07-24');
    $this->otherRun = productionRun('2026-07-24');

    $this->positions = [
        // One mix filled into two sizes.
        'mix 100' => legacyPosition($this->run, $blend100, 2, '2607241', [$a1->id => 120, $b1->id => 80]),
        'mix 250' => legacyPosition($this->run, $blend250, 1, '2607241', [$a1->id => 150, $b1->id => 100]),
        // A second, separate mix of the same blend.
        'other mix' => legacyPosition($this->run, $blend100, 1, '2607242', [$a2->id => 60, $b1->id => 40]),
        'passthrough' => legacyPosition($this->run, $single100, 3, 'A-1', [$a1->id => 300]),
        'stale passthrough' => legacyPosition($this->run, $single100, 1, 'B-1', [$a2->id => 100]),
        'no charge' => legacyPosition($this->run, $single100, 1, null, [$a1->id => 100]),
        'not calculatable' => legacyPosition($this->run, $single100, 1, 'CHARGE_NOT_CALCULATABLE', [$a2->id => 100]),
        'unworked' => legacyPosition($this->run, $blend100, 4, null),
        'uploaded without draws' => legacyPosition($this->run, $single100, 2, 'X-9', uploaded: true),
        // Another run reusing a generated number.
        'collision' => legacyPosition($this->otherRun, $blend100, 1, '2607241', [$a1->id => 60, $b1->id => 40]),
    ];

    $this->report = app(BackfillHistoricalBatches::class)->run();
});

describe('historical batch backfill', function () {
    it('reports what it created', function () {
        expect($this->report->toArray())->toBe([
            'alreadyBackfilled' => false,
            'batchesCreated' => 9,
            'postedBatches' => 8,
            'draftBatches' => 1,
            'outputsMigrated' => 10,
            'allocationsMigrated' => 10,
            'verifiedPassthroughs' => 1,
            'unverifiedNumbers' => 5,
            'generatedNumbers' => 2,
            'legacyCollisions' => 1,
        ]);
    });

    it('turns one mix filled into two sizes into one batch with two outputs', function () {
        $batch = batchOfPosition($this->positions['mix 100']);

        expect(batchOfPosition($this->positions['mix 250'])->is($batch))->toBeTrue()
            ->and($batch->status)->toBe(BatchStatus::Posted)
            ->and($batch->posted_at->toDateString())->toBe('2026-07-24')
            ->and($batch->posted_by)->toBe($this->run->user_id)
            ->and($batch->recipe_version_id)->toBe($this->blend->activeRecipeVersion->id)
            ->and($batch->outputs->map->only('quantity', 'unit_fill_weight')->sortBy('quantity')->values()->all())->toBe([
                ['quantity' => 1, 'unit_fill_weight' => '250.000'],
                ['quantity' => 2, 'unit_fill_weight' => '100.000'],
            ])
            ->and($batch->allocations->mapWithKeys(fn (BatchAllocation $allocation): array => [$allocation->bag_id => $allocation->actual_quantity])->all())
            ->toEqual([$this->containers['a1']->id => '270.000', $this->containers['b1']->id => '180.000'])
            ->and($batch->allocations->every(fn (BatchAllocation $allocation): bool => $allocation->planned_quantity === $allocation->actual_quantity))->toBeTrue();
    });

    it('keeps a separate mix of the same blend apart', function () {
        expect(batchOfPosition($this->positions['other mix'])->is(batchOfPosition($this->positions['mix 100'])))->toBeFalse();
    });

    it('verifies a single-lot number against the drawn lot', function () {
        $batch = batchOfPosition($this->positions['passthrough']);

        expect($batch->printed_lot_number)->toBe('A-1')
            ->and($batch->provenance_lot_id)->toBe($this->containers['a1']->lot_id)
            ->and($batch->is_generated_lot_number)->toBeFalse()
            ->and($batch->printed_number_unverified)->toBeFalse();
    });

    it('flags a printed number that does not match the drawn lot', function () {
        $batch = batchOfPosition($this->positions['stale passthrough']);
        $lot = $this->containers['a2']->lot;

        expect($batch->printed_lot_number)->toBe('B-1')
            ->and($batch->provenance_lot_id)->toBeNull()
            ->and($batch->printed_number_unverified)->toBeTrue()
            ->and($batch->printed_number_discrepancy)->toBe("Printed 'B-1' does not match drawn lot 'A-2' (lot #{$lot->id})");
    });

    it('flags runs without a calculable number', function (string $position) {
        $batch = batchOfPosition($this->positions[$position]);

        expect($batch->printed_lot_number)->toBeNull()
            ->and($batch->printed_number_unverified)->toBeTrue()
            ->and($batch->printed_number_discrepancy)->toBe('Legacy position had no calculable charge');
    })->with(['no charge', 'not calculatable']);

    it('flags an uploaded run without recorded containers', function () {
        $batch = batchOfPosition($this->positions['uploaded without draws']);

        expect($batch->status)->toBe(BatchStatus::Posted)
            ->and($batch->printed_lot_number)->toBe('X-9')
            ->and($batch->printed_number_unverified)->toBeTrue()
            ->and($batch->outputs->first()->uploaded_to_external)->toBeTrue();
    });

    it('keeps generated numbers unique and flags a reused one', function () {
        $original = batchOfPosition($this->positions['mix 100']);
        $reused = batchOfPosition($this->positions['collision']);

        expect($original->generated_lot_number)->toBe('2607241')
            ->and($original->is_generated_lot_number)->toBeTrue()
            ->and($reused->printed_lot_number)->toBe('2607241')
            ->and($reused->generated_lot_number)->toBeNull()
            ->and($reused->printed_number_unverified)->toBeTrue();
    });

    it('advances the day sequence past the backfilled numbers', function () {
        expect(app(BatchLotNumberGenerator::class)->nextForDate(CarbonImmutable::parse('2026-07-24')))->toBe('2607243')
            ->and(app(BatchLotNumberGenerator::class)->nextForDate(CarbonImmutable::parse('2026-07-25')))->toBe('2607251');
    });

    it('leaves an unworked position as a draft', function () {
        $batch = batchOfPosition($this->positions['unworked']);

        expect($batch->status)->toBe(BatchStatus::Draft)
            ->and($batch->printed_lot_number)->toBeNull()
            ->and($batch->posted_at)->toBeNull()
            ->and($batch->allocations)->toBeEmpty();
    });

    it('does not touch the stock ledger', function () {
        expect(DB::table('stock_documents')->count())->toBe(0);
    });

    it('does nothing when run again', function () {
        expect(app(BackfillHistoricalBatches::class)->run()->alreadyBackfilled)->toBeTrue()
            ->and(ProductionBatch::count())->toBe(9);
    });

    it('rolls back and runs again through its migration', function () {
        $migration = require database_path('migrations/2026_12_04_193435_backfill_historical_production_batches.php');

        $migration->down();

        expect(ProductionBatch::count())->toBe(0)
            ->and(DB::table('batch_outputs')->count())->toBe(0)
            ->and(DB::table('number_sequences')->where('key', 'like', 'batch_charge:%')->exists())->toBeFalse()
            ->and(BottlePosition::count())->toBe(10);

        $migration->up();

        expect(ProductionBatch::count())->toBe(9)
            ->and(batchOfPosition($this->positions['passthrough'])->printed_lot_number)->toBe('A-1');
    });
});

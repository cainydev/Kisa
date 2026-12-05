<?php

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\BatchLotNumberGenerator;
use App\Domain\Stock\Models\Lot;
use App\Models\Bottle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The historical batch backfill, run the way it runs in production: the
 * schema is rolled back to before the legacy retirement chain, legacy rows
 * are written, and the chain migrates forward up to the batch backfill.
 */
const BATCH_BACKFILL = '2026_12_05_100300_backfill_historical_production_batches';

function batchOfPosition(int $position): ProductionBatch
{
    return ProductionBatch::query()
        ->whereHas('outputs', fn ($query) => $query->where('legacy_bottle_position_id', $position))
        ->with(['outputs', 'allocations'])
        ->sole();
}

beforeEach(function () {
    $this->previousConnection = useIsolatedDatabase();
    rollBackMigrationsFrom(LEGACY_CHAIN_START);

    $materialA = legacyMaterial('Material A');
    $materialB = legacyMaterial('Material B');
    $this->blend = legacyProduct('Blend A', [$materialA['item'] => 60, $materialB['item'] => 40]);
    $single = legacyProduct('Product A', [$materialA['item'] => 100]);
    $blend100 = legacyVariant($this->blend, 100);
    $blend250 = legacyVariant($this->blend, 250);
    $single100 = legacyVariant($single, 100);

    $a1 = legacyContainer($materialA, 5000, null, ['charge' => 'A-1']);
    $a2 = legacyContainer($materialA, 5000, null, ['charge' => 'A-2']);
    $b1 = legacyContainer($materialB, 5000, null, ['charge' => 'B-1']);
    $this->containers = compact('a1', 'a2', 'b1');

    $this->run = legacyRun('2026-07-24');
    $otherRun = legacyRun('2026-07-24');

    $this->positions = [
        // One mix filled into two sizes.
        'mix 100' => legacyPosition($this->run, $blend100, 2, '2607241', [$a1 => 120, $b1 => 80]),
        'mix 250' => legacyPosition($this->run, $blend250, 1, '2607241', [$a1 => 150, $b1 => 100]),
        // A second, separate mix of the same blend.
        'other mix' => legacyPosition($this->run, $blend100, 1, '2607242', [$a2 => 60, $b1 => 40]),
        'passthrough' => legacyPosition($this->run, $single100, 3, 'A-1', [$a1 => 300]),
        'stale passthrough' => legacyPosition($this->run, $single100, 1, 'B-1', [$a2 => 100]),
        'no charge' => legacyPosition($this->run, $single100, 1, null, [$a1 => 100]),
        'not calculatable' => legacyPosition($this->run, $single100, 1, 'CHARGE_NOT_CALCULATABLE', [$a2 => 100]),
        'unworked' => legacyPosition($this->run, $blend100, 4, null),
        'uploaded without draws' => legacyPosition($this->run, $single100, 2, 'X-9', uploaded: true),
        // Another run reusing a generated number.
        'collision' => legacyPosition($otherRun, $blend100, 1, '2607241', [$a1 => 60, $b1 => 40]),
    ];

    runMigrationsBetween(LEGACY_CHAIN_START, BATCH_BACKFILL);
});

afterEach(function () {
    leaveIsolatedDatabase($this->previousConnection);
});

describe('historical batch backfill', function () {
    it('creates one batch per mix, one output per position and one allocation per container', function () {
        expect(ProductionBatch::count())->toBe(9)
            ->and(ProductionBatch::where('status', BatchStatus::Posted->value)->count())->toBe(8)
            ->and(ProductionBatch::where('status', BatchStatus::Draft->value)->count())->toBe(1)
            ->and(DB::table('batch_outputs')->count())->toBe(10)
            ->and(BatchAllocation::count())->toBe(10)
            ->and(ProductionBatch::where('printed_number_unverified', true)->count())->toBe(5)
            ->and(ProductionBatch::whereNotNull('generated_lot_number')->count())->toBe(2);
    });

    it('turns one mix filled into two sizes into one batch with two outputs', function () {
        $batch = batchOfPosition($this->positions['mix 100']);

        expect(batchOfPosition($this->positions['mix 250'])->is($batch))->toBeTrue()
            ->and($batch->status)->toBe(BatchStatus::Posted)
            ->and($batch->posted_at->toDateString())->toBe('2026-07-24')
            ->and($batch->posted_by)->toBe(Bottle::find($this->run)->user_id)
            ->and($batch->recipe_version_id)->toBe(DB::table('recipe_versions')->where('product_id', $this->blend)->value('id'))
            ->and($batch->outputs->map->only('quantity', 'unit_fill_weight')->sortBy('quantity')->values()->all())->toBe([
                ['quantity' => 1, 'unit_fill_weight' => '250.000'],
                ['quantity' => 2, 'unit_fill_weight' => '100.000'],
            ])
            ->and($batch->allocations->mapWithKeys(fn (BatchAllocation $allocation): array => [$allocation->container_id => $allocation->actual_quantity])->all())
            ->toEqual([$this->containers['a1'] => '270.000', $this->containers['b1'] => '180.000'])
            ->and($batch->allocations->every(fn (BatchAllocation $allocation): bool => $allocation->planned_quantity === $allocation->actual_quantity))->toBeTrue();
    });

    it('keeps a separate mix of the same blend apart', function () {
        expect(batchOfPosition($this->positions['other mix'])->is(batchOfPosition($this->positions['mix 100'])))->toBeFalse();
    });

    it('verifies a single-lot number against the drawn lot', function () {
        $batch = batchOfPosition($this->positions['passthrough']);

        expect($batch->printed_lot_number)->toBe('A-1')
            ->and($batch->provenance_lot_id)->toBe((int) DB::table('stock_containers')->where('id', $this->containers['a1'])->value('lot_id'))
            ->and($batch->is_generated_lot_number)->toBeFalse()
            ->and($batch->printed_number_unverified)->toBeFalse();
    });

    it('flags a printed number that does not match the drawn lot', function () {
        $batch = batchOfPosition($this->positions['stale passthrough']);
        $lot = Lot::find(DB::table('stock_containers')->where('id', $this->containers['a2'])->value('lot_id'));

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

    it('posts no consumption documents of its own', function () {
        expect(ProductionBatch::whereNotNull('consumption_document_id')->exists())->toBeFalse()
            ->and(DB::table('stock_documents')->where('actor_source', '!=', 'migration')->exists())->toBeFalse();
    });

    it('does nothing when run again', function () {
        (require database_path('migrations/'.BATCH_BACKFILL.'.php'))->up();

        expect(ProductionBatch::count())->toBe(9);
    });

    it('rolls back and runs again through its migration', function () {
        $migration = require database_path('migrations/'.BATCH_BACKFILL.'.php');

        $migration->down();

        expect(ProductionBatch::count())->toBe(0)
            ->and(DB::table('batch_outputs')->count())->toBe(0)
            ->and(DB::table('number_sequences')->where('key', 'like', 'batch_charge:%')->exists())->toBeFalse()
            ->and(DB::table('bottle_positions')->count())->toBe(10);

        $migration->up();

        expect(ProductionBatch::count())->toBe(9)
            ->and(batchOfPosition($this->positions['passthrough'])->printed_lot_number)->toBe('A-1');
    });
});

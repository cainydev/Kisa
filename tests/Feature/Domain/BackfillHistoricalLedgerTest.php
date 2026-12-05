<?php

use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Services\StockQuery;
use App\Domain\Stock\Support\Thousandths;
use Illuminate\Support\Facades\DB;

/**
 * The historical ledger backfill, run the way it runs in production: the
 * schema is rolled back to before the legacy retirement chain, legacy rows
 * are written, and the chain migrates forward up to the ledger backfill.
 */
const LEDGER_BACKFILL = '2026_12_05_100200_backfill_historical_stock_ledger';

/**
 * Draw from a legacy container once per date: date => grams.
 *
 * @param  array{item: int, row: int, name: string}  $material
 * @param  array<string, float>  $draws
 */
function drawHistorically(array $material, int $container, array $draws): void
{
    $variant = legacyVariant(legacyProduct("Product of {$material['name']} #{$container}", [$material['item'] => 100]), 100);

    foreach ($draws as $date => $grams) {
        legacyPosition(legacyRun($date), $variant, 1, null, [$container => $grams]);
    }
}

/**
 * Grams of the container across all internal locations.
 */
function internalStockOf(int $container): string
{
    $total = StockBalance::query()
        ->where('container_id', $container)
        ->whereHas('location', fn ($query) => $query->where('type', LocationType::Internal->value))
        ->get()
        ->sum(fn (StockBalance $balance): int => Thousandths::parse($balance->getRawOriginal('quantity_on_hand')));

    return Thousandths::format($total);
}

/**
 * @return list<string>
 */
function reasonsOf(int $container): array
{
    return StockDocument::query()
        ->whereHas('entries', fn ($query) => $query->where('container_id', $container))
        ->orderBy('id')
        ->get()
        ->map(fn (StockDocument $document): string => $document->type->value.($document->reason ? ":{$document->reason->value}" : ''))
        ->all();
}

beforeEach(function () {
    $this->previousConnection = useIsolatedDatabase();
    rollBackMigrationsFrom(LEGACY_CHAIN_START);

    // Normal: two fractional draws; a sibling with a partial waste booking.
    $this->materialA = legacyMaterial('Material A');
    $this->normal = legacyContainer($this->materialA, 1000, '2026-01-10');
    drawHistorically($this->materialA, $this->normal, ['2026-02-01' => 125.5, '2026-02-15' => 74.25]);
    $this->partlyWasted = legacyContainer($this->materialA, 500, '2026-01-10', ['trashed' => 100]);

    // Group A: discarded with the half-gram remainder rounded up into trashed.
    $materialB = legacyMaterial('Material B');
    $this->rounded = legacyContainer($materialB, 1000, '2026-01-12', ['trashed' => 42, 'deleted_at' => '2026-03-01 10:00:00']);
    drawHistorically($materialB, $this->rounded, ['2026-02-03' => 958.5]);

    // Group B: the last draw takes the container 120.5 g below zero.
    $materialC = legacyMaterial('Material C');
    $this->drifted = legacyContainer($materialC, 500, '2026-01-15');
    drawHistorically($materialC, $this->drifted, ['2026-03-01' => 300, '2026-03-05' => 320.5]);

    // Group C: overdrawn on day 1, drawn again on day 2.
    $materialD = legacyMaterial('Material D');
    $this->unattributed = legacyContainer($materialD, 200, '2026-01-20');
    drawHistorically($materialD, $this->unattributed, ['2026-04-01' => 250, '2026-04-02' => 100]);

    // Overdrawn and discarded with the old negative trashed.
    $materialE = legacyMaterial('Material E');
    $this->negativeTrash = legacyContainer($materialE, 1000, '2026-01-25', ['trashed' => -384, 'deleted_at' => '2026-05-02 10:00:00']);
    drawHistorically($materialE, $this->negativeTrash, ['2026-05-01' => 1384]);

    // Raw-deleted through the old "Entsorgen": 1000 g left, trashed 0.
    $this->rawDeleted = legacyContainer(legacyMaterial('Material F'), 1000, '2026-02-01', ['deleted_at' => '2026-02-10 10:00:00']);

    // Unreleased and untouched: still in quality inspection.
    $this->held = legacyContainer(legacyMaterial('Material G'), 2000, '2026-06-01', ['lot_status' => 'quality_inspection']);

    // An overdrawn active container next to a healthy one of the same material.
    $this->materialH = legacyMaterial('Material H');
    $this->overdrawnSibling = legacyContainer($this->materialH, 100, '2026-01-05');
    drawHistorically($this->materialH, $this->overdrawnSibling, ['2026-02-01' => 130]);
    $this->healthySibling = legacyContainer($this->materialH, 500, '2026-01-05');

    runMigrationsBetween(LEGACY_CHAIN_START, LEDGER_BACKFILL);
});

afterEach(function () {
    leaveIsolatedDatabase($this->previousConnection);
});

describe('historical ledger backfill', function () {
    it('leaves a ledger that reconciles', function () {
        expect(app(InventoryLedger::class)->reconcile())->toBe([]);
    });

    it('posts every receipt, draw and anomaly as a migration document', function () {
        $adjusted = StockDocument::where('type', StockDocumentType::Adjustment->value)->with('entries')->get()
            ->sum(fn (StockDocument $document): int => abs(Thousandths::parse($document->entries->first()->getRawOriginal('quantity'))));

        expect(StockDocument::count())->toBe(27)
            ->and(StockDocument::where('actor_source', '!=', ActorSource::Migration->value)->exists())->toBeFalse()
            ->and(StockDocument::where('type', StockDocumentType::Receipt->value)->count())->toBe(10)
            ->and(StockDocument::where('type', StockDocumentType::ProductionIssue->value)->count())->toBe(9)
            ->and(Thousandths::format($adjusted))->toBe('684.500');
    });

    it('leaves each active container holding size minus draws minus waste, never below zero', function () {
        expect(internalStockOf($this->normal))->toBe('800.250')
            ->and(internalStockOf($this->partlyWasted))->toBe('400.000')
            ->and(internalStockOf($this->drifted))->toBe('0.000')
            ->and(internalStockOf($this->unattributed))->toBe('0.000')
            ->and(internalStockOf($this->held))->toBe('2000.000');
    });

    it('keeps a healthy container whole next to an overdrawn sibling', function () {
        // The legacy per-material sum let the overdrawn container's -30 g eat
        // into its sibling (470 g); the ledger books the overdraw as an
        // adjustment and keeps the sibling's 500 g whole.
        expect(app(StockQuery::class)->onHandByItem([$this->materialH['item']])->first()->total())->toBe(500.0)
            ->and(internalStockOf($this->overdrawnSibling))->toBe('0.000');
    });

    it('empties every discarded container', function () {
        foreach ([$this->rounded, $this->negativeTrash, $this->rawDeleted] as $container) {
            expect(internalStockOf($container))->toBe('0.000');
        }
    });

    it('books each anomaly with its reason', function () {
        expect(reasonsOf($this->normal))->toBe(['receipt', 'production_issue', 'production_issue'])
            ->and(reasonsOf($this->partlyWasted))->toBe(['receipt', 'loss:discard'])
            ->and(reasonsOf($this->rounded))->toBe(['receipt', 'production_issue', 'loss:discard_rounding'])
            ->and(reasonsOf($this->drifted))->toBe(['receipt', 'production_issue', 'adjustment:derived_amount_drift', 'production_issue'])
            ->and(reasonsOf($this->unattributed))->toBe([
                'receipt',
                'adjustment:unattributed_draw', 'production_issue',
                'adjustment:derived_amount_drift', 'production_issue',
            ])
            ->and(reasonsOf($this->negativeTrash))->toBe(['receipt', 'adjustment:derived_amount_drift', 'production_issue'])
            ->and(reasonsOf($this->rawDeleted))->toBe(['receipt', 'loss:unrecorded_discard']);
    });

    it('books only what was physically left for a rounded discard', function () {
        $loss = StockDocument::where('reason', StockMovementReason::DiscardRounding->value)->firstOrFail();

        expect($loss->entries->pluck('quantity')->all())->toBe(['-41.500', '41.500'])
            ->and($loss->note)->toBe("Historical backfill: container #{$this->rounded} legacy trashed 42 g exceeded the remaining 41.500 g");
    });

    it('dates each movement by its legacy event', function () {
        $dates = StockDocument::query()
            ->whereHas('entries', fn ($query) => $query->where('container_id', $this->drifted))
            ->orderBy('id')
            ->get()
            ->map(fn (StockDocument $document): string => $document->occurred_at->toDateString())
            ->all();

        expect($dates)->toBe(['2026-01-15', '2026-03-01', '2026-03-05', '2026-03-05'])
            ->and(StockDocument::where('type', StockDocumentType::Receipt->value)->orderBy('id')->first()->document_number)
            ->toBe('DOC-2026-000001');
    });

    it('receives an unreleased, untouched lot into quarantine', function () {
        $balance = StockBalance::where('container_id', $this->held)->sole();

        expect($balance->location->code->value)->toBe('quarantine')
            ->and($balance->quantity_on_hand)->toBe('2000.000');
    });

    it('does nothing when run again', function () {
        $documents = StockDocument::count();

        (require database_path('migrations/'.LEDGER_BACKFILL.'.php'))->up();

        expect(StockDocument::count())->toBe($documents);
    });

    it('removes its documents and rebuilds empty balances on rollback', function () {
        $migration = require database_path('migrations/'.LEDGER_BACKFILL.'.php');

        $migration->down();

        expect(StockDocument::count())->toBe(0)
            ->and(DB::table('stock_ledger_entries')->count())->toBe(0)
            ->and(StockBalance::count())->toBe(0)
            ->and(DB::table('number_sequences')->where('key', 'like', 'stock_doc:%')->exists())->toBeFalse();

        $migration->up();

        expect(StockDocument::count())->toBe(27)
            ->and(app(InventoryLedger::class)->reconcile())->toBe([]);
    });
});

describe('after the legacy schema is retired', function () {
    beforeEach(function () {
        runMigrationsBetween('2026_12_05_100300_backfill_historical_production_batches', '2026_12_05_100400_retire_legacy_inventory_and_bottling_schema');
    });

    it('relinks each historical draw to the production batch it became', function () {
        $issue = StockDocument::where('type', StockDocumentType::ProductionIssue->value)->orderBy('id')->firstOrFail();

        expect($issue->reference)->toBeInstanceOf(ProductionBatch::class)
            ->and($issue->reference->allocations->pluck('container_id')->all())->toBe([$this->normal])
            ->and(StockDocument::where('reference_type', 'App\\Models\\BottlePosition')->exists())->toBeFalse();
    });

    it('keeps the stock it booked, read from the canonical containers', function () {
        expect(app(StockQuery::class)->containerBreakdown([$this->normal, $this->partlyWasted])->map->toArray()->all())->toBe([
            $this->normal => ['total' => 1000.0, 'trashed' => 0.0, 'used' => 199.75, 'free' => 800.25],
            $this->partlyWasted => ['total' => 500.0, 'trashed' => 100.0, 'used' => 0.0, 'free' => 400.0],
        ]);
    });

    it('closes the discarded containers', function () {
        expect(StockContainer::query()->find($this->rounded)->status->value)->toBe('closed')
            ->and(StockContainer::query()->find($this->negativeTrash)->status->value)->toBe('empty')
            ->and(StockContainer::query()->find($this->rawDeleted)->status->value)->toBe('empty')
            ->and(StockContainer::query()->find($this->normal)->isOpen())->toBeTrue();
    });
});

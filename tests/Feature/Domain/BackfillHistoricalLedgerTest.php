<?php

use App\Domain\Stock\DTOs\BackfillReport;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Services\BackfillHistoricalLedger;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Bag;
use App\Models\BottlePosition;
use App\Models\Herb;
use App\Models\Variant;
use App\Support\Stats\HerbStock;
use Illuminate\Support\Facades\DB;

/**
 * Draw from a bag once per date: date => grams.
 *
 * @param  array<string, float>  $draws
 */
function drawHistorically(Bag $bag, array $draws): void
{
    $variant = Variant::where('product_id', $bag->herb->products()->value('products.id'))->first()
        ?? productVariant("Product of {$bag->herb->name}", [$bag->herb_id => 100]);

    foreach ($draws as $date => $grams) {
        bottleFrom($variant, 1, $date, [$bag], [$bag->id => $grams]);
    }
}

function legacyBagOf(Herb $herb, int $size, string $deliveredOn, array $attributes = []): Bag
{
    return containerOf($herb, $size, ['delivery_id' => deliveryOn($deliveredOn, $herb->supplier)->id, ...$attributes]);
}

/**
 * Grams of the bag across all internal locations.
 */
function internalStockOf(Bag $bag): string
{
    $total = StockBalance::query()
        ->where('bag_id', $bag->id)
        ->whereHas('location', fn ($query) => $query->where('type', LocationType::Internal->value))
        ->get()
        ->sum(fn (StockBalance $balance): int => Thousandths::parse($balance->getRawOriginal('quantity_on_hand')));

    return Thousandths::format($total);
}

function internalStockOfHerb(Herb $herb): float
{
    return round(
        Bag::withTrashed()->where('herb_id', $herb->id)->get()->sum(fn (Bag $bag): float => (float) internalStockOf($bag)),
        HerbStock::PRECISION,
    );
}

/**
 * @return list<string>
 */
function reasonsOf(Bag $bag): array
{
    return StockDocument::query()
        ->whereHas('entries', fn ($query) => $query->where('bag_id', $bag->id))
        ->orderBy('id')
        ->get()
        ->map(fn (StockDocument $document): string => $document->type->value.($document->reason ? ":{$document->reason->value}" : ''))
        ->all();
}

beforeEach(function () {
    // Normal: two fractional draws; a sibling with a partial waste booking.
    $this->materialA = materialNamed('Material A');
    $this->normal = legacyBagOf($this->materialA, 1000, '2026-01-10');
    drawHistorically($this->normal, ['2026-02-01' => 125.5, '2026-02-15' => 74.25]);
    $this->partlyWasted = legacyBagOf($this->materialA, 500, '2026-01-10', ['trashed' => 100]);

    // Group A: discarded with the half-gram remainder rounded up into trashed.
    $this->rounded = legacyBagOf(materialNamed('Material B'), 1000, '2026-01-12');
    drawHistorically($this->rounded, ['2026-02-03' => 958.5]);
    $this->rounded->forceFill(['trashed' => 42])->save();
    $this->rounded->delete();

    // Group B: the last draw takes the bag 120.5 g below zero.
    $this->drifted = legacyBagOf(materialNamed('Material C'), 500, '2026-01-15');
    drawHistorically($this->drifted, ['2026-03-01' => 300, '2026-03-05' => 320.5]);

    // Group C: overdrawn on day 1, drawn again on day 2.
    $this->unattributed = legacyBagOf(materialNamed('Material D'), 200, '2026-01-20');
    drawHistorically($this->unattributed, ['2026-04-01' => 250, '2026-04-02' => 100]);

    // Overdrawn and discarded with the old negative trashed.
    $this->negativeTrash = legacyBagOf(materialNamed('Material E'), 1000, '2026-01-25');
    drawHistorically($this->negativeTrash, ['2026-05-01' => 1384]);
    $this->negativeTrash->forceFill(['trashed' => -384])->save();
    $this->negativeTrash->delete();

    // Raw-deleted through the old "Entsorgen": 1000 g left, trashed 0.
    $this->rawDeleted = legacyBagOf(materialNamed('Material F'), 1000, '2026-02-01');
    $this->rawDeleted->delete();

    // Unreleased and untouched: still in quality inspection.
    $this->held = legacyBagOf(materialNamed('Material G'), 2000, '2026-06-01');
    $this->held->lot->update(['status' => LotStatus::QualityInspection]);

    // An overdrawn active bag next to a healthy one of the same herb.
    $this->materialH = materialNamed('Material H');
    $this->overdrawnSibling = legacyBagOf($this->materialH, 100, '2026-01-05');
    drawHistorically($this->overdrawnSibling, ['2026-02-01' => 130]);
    $this->healthySibling = legacyBagOf($this->materialH, 500, '2026-01-05');

    $this->report = app(BackfillHistoricalLedger::class)->run();
});

describe('historical backfill', function () {
    it('leaves a ledger that reconciles', function () {
        expect(app(InventoryLedger::class)->reconcile())->toBe([]);
    });

    it('reports what it posted and which anomalies it booked', function () {
        expect($this->report)->toBeInstanceOf(BackfillReport::class)
            ->and($this->report->toArray())->toBe([
                'alreadyBackfilled' => false,
                'bagsProcessed' => 10,
                'receiptsPosted' => 10,
                'consumptionsPosted' => 9,
                'discardsPosted' => 1,
                'discardRoundings' => 1,
                'derivedAmountDrifts' => 4,
                'unattributedDraws' => 1,
                'negativeTrashedSkipped' => 1,
                'unrecordedDiscardsClosed' => 1,
                'adjustmentGrams' => '684.500',
            ])
            ->and(StockDocument::count())->toBe(27)
            ->and(StockDocument::where('actor_source', '!=', ActorSource::Migration->value)->exists())->toBeFalse();
    });

    it('leaves every active bag holding size minus draws minus waste, never below zero', function () {
        foreach (Bag::all() as $bag) {
            $expected = max(0, $bag->size - $bag->ingredients->sum('amount') - max(0, $bag->trashed));

            expect(internalStockOf($bag))->toBe(Thousandths::format(Thousandths::parse((float) $expected)), "bag #{$bag->id}");
        }

        expect(internalStockOf($this->normal))->toBe('800.250')
            ->and(internalStockOf($this->partlyWasted))->toBe('400.000');
    });

    it('matches the canonical herb stock for every herb without an overdrawn sibling', function () {
        foreach (Herb::where('id', '!=', $this->materialH->id)->get() as $herb) {
            expect(internalStockOfHerb($herb))->toBe(HerbStock::forBags($herb->bags), $herb->name);
        }
    });

    it('does not net an overdrawn bag against its healthy sibling', function () {
        // HerbStock sums per-bag remainders, so the -30 g of the overdrawn bag
        // eats into its sibling; the ledger books the overdraw as an adjustment
        // and keeps the sibling's 500 g whole.
        expect(HerbStock::forBags($this->materialH->bags))->toBe(470.0)
            ->and(internalStockOfHerb($this->materialH))->toBe(500.0)
            ->and(internalStockOf($this->overdrawnSibling))->toBe('0.000');
    });

    it('empties every discarded bag', function () {
        foreach ([$this->rounded, $this->negativeTrash, $this->rawDeleted] as $bag) {
            expect(internalStockOf($bag))->toBe('0.000');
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
            ->and($loss->note)->toBe("Historical backfill: bag #{$this->rounded->id} legacy trashed 42 g exceeded the remaining 41.500 g");
    });

    it('dates each movement by its legacy event', function () {
        $dates = StockDocument::query()
            ->whereHas('entries', fn ($query) => $query->where('bag_id', $this->drifted->id))
            ->orderBy('id')
            ->get()
            ->map(fn (StockDocument $document): string => $document->occurred_at->toDateString())
            ->all();

        expect($dates)->toBe(['2026-01-15', '2026-03-01', '2026-03-05', '2026-03-05'])
            ->and(StockDocument::where('type', StockDocumentType::Receipt->value)->orderBy('id')->first()->document_number)
            ->toBe('DOC-2026-000001');
    });

    it('receives an unreleased, untouched lot into quarantine', function () {
        $balance = StockBalance::where('bag_id', $this->held->id)->sole();

        expect($balance->location->code->value)->toBe('quarantine')
            ->and($balance->quantity_on_hand)->toBe('2000.000');
    });

    it('links consumptions to their bottle positions', function () {
        $issue = StockDocument::where('type', StockDocumentType::ProductionIssue->value)->orderBy('id')->firstOrFail();

        expect($issue->reference)->toBeInstanceOf(BottlePosition::class)
            ->and($issue->reference->ingredients->pluck('bag_id')->all())->toBe([$this->normal->id]);
    });

    it('does nothing when run again', function () {
        $documents = StockDocument::count();

        $again = app(BackfillHistoricalLedger::class)->run();

        expect($again->alreadyBackfilled)->toBeTrue()
            ->and($again->bagsProcessed)->toBe(0)
            ->and(StockDocument::count())->toBe($documents);
    });
});

describe('rolling the backfill migration back', function () {
    it('removes the migration documents and rebuilds empty balances', function () {
        $migration = require database_path('migrations/2026_12_04_190158_backfill_historical_stock_ledger.php');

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

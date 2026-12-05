<?php

use App\Domain\Catalog\Models\Item;
use App\Domain\Catalog\Models\VariantPackagingLine;
use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\Actions\ReverseProductionBatch;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Reporting\Models\ItemForecast;
use App\Domain\Reporting\Services\ItemForecastService;
use App\Domain\Reporting\Services\MassBalanceReport;
use App\Domain\Stock\Actions\PostPooledInventoryAdjustment;
use App\Domain\Stock\Actions\ReceivePooledStock;
use App\Domain\Stock\Actions\RecordPooledStockLoss;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Exceptions\InsufficientStockException;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\PooledStock;
use App\Domain\Stock\Support\Thousandths;
use App\Filament\Widgets\Reorder;
use App\Models\Variant;
use App\Services\Stats\DepletionForecast;
use App\Services\Stats\OpenOrderReservations;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(operatorUser());

    $this->material = materialNamed('Material A');
    $this->pouch = Item::createPackaging('Pouch S', 'Pouch S 100 g');
    $this->label = Item::createPackaging('Label S');

    $this->product = publishedProduct('Blend A', [$this->material->id => 100]);
    $this->variant = $this->product->variants->first();
    $this->container = stockedContainer($this->material, 'A-1', 2000);
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * The pooled warehouse stock of a packaging item, in pieces.
 */
function piecesOf(Item $item): float
{
    return PooledStock::onHand($item) / Thousandths::SCALE;
}

function packWith(Variant $variant, Item $packaging, float $perUnit = 1): VariantPackagingLine
{
    return $variant->packagingLines()->create(['item_id' => $packaging->id, 'quantity_per_unit' => $perUnit]);
}

function receivePieces(Item $item, int $pieces): StockDocument
{
    return app(ReceivePooledStock::class)->execute($item, $pieces, actor: operatorUser());
}

describe('pooled ledger stock', function () {
    it('receives packaging into the warehouse without a lot or container', function () {
        $receipt = receivePieces($this->pouch, 500);

        $balance = StockBalance::query()->where('balance_key', StockBalance::makeKey(locationId(LocationCode::Warehouse), $this->pouch->id, null, null))->firstOrFail();

        expect($receipt->type)->toBe(StockDocumentType::Receipt)
            ->and($receipt->entries->pluck('lot_id')->unique()->all())->toBe([null])
            ->and($receipt->entries->pluck('container_id')->unique()->all())->toBe([null])
            ->and($balance->balance_key)->toEndWith(":{$this->pouch->id}:0:0")
            ->and(piecesOf($this->pouch))->toBe(500.0)
            ->and($receipt->reference->is($this->pouch))->toBeTrue();
    });

    it('sets the stock to a count and books only the difference', function () {
        receivePieces($this->pouch, 500);

        $correction = app(PostPooledInventoryAdjustment::class)->execute($this->pouch, 480, note: 'Inventur');

        expect($correction->type)->toBe(StockDocumentType::Adjustment)
            ->and($correction->reason)->toBe(StockMovementReason::Stocktake)
            ->and($correction->entries->pluck('location_id')->all())->toBe([locationId(LocationCode::Warehouse), locationId(LocationCode::Adjustment)])
            ->and(piecesOf($this->pouch))->toBe(480.0);

        $surplus = app(PostPooledInventoryAdjustment::class)->execute($this->pouch, 510);

        expect($surplus->entries->pluck('location_id')->all())->toBe([locationId(LocationCode::Adjustment), locationId(LocationCode::Warehouse)])
            ->and(piecesOf($this->pouch))->toBe(510.0);
    });

    it('books nothing when the count matches', function () {
        receivePieces($this->pouch, 500);

        expect(app(PostPooledInventoryAdjustment::class)->execute($this->pouch, 500))->toBeNull()
            ->and(StockDocument::where('type', StockDocumentType::Adjustment->value)->count())->toBe(0);
    });

    it('refuses a negative count', function () {
        expect(fn () => app(PostPooledInventoryAdjustment::class)->execute($this->pouch, -1))
            ->toThrow(DomainException::class, 'nicht negativ');
    });

    it('books a loss to scrap and refuses more than is there', function () {
        receivePieces($this->pouch, 100);

        $loss = app(RecordPooledStockLoss::class)->execute($this->pouch, 20, StockMovementReason::Discard, note: 'Fehldruck');

        expect($loss->type)->toBe(StockDocumentType::Loss)
            ->and($loss->entries->pluck('location_id')->all())->toBe([locationId(LocationCode::Warehouse), locationId(LocationCode::Scrap)])
            ->and(piecesOf($this->pouch))->toBe(80.0);

        expect(fn () => app(RecordPooledStockLoss::class)->execute($this->pouch, 81, StockMovementReason::Discard))
            ->toThrow(InsufficientStockException::class);
    });

    it('refuses a reason that is not a loss', function () {
        receivePieces($this->pouch, 10);

        expect(fn () => app(RecordPooledStockLoss::class)->execute($this->pouch, 1, StockMovementReason::Stocktake))
            ->toThrow(DomainException::class, 'kein Verlustgrund');
    });

    it('refuses lot-tracked raw materials', function () {
        expect(fn () => app(ReceivePooledStock::class)->execute($this->material, 10))->toThrow(DomainException::class, 'Sammelbestand')
            ->and(fn () => app(PostPooledInventoryAdjustment::class)->execute($this->material, 10))->toThrow(DomainException::class, 'Sammelbestand')
            ->and(fn () => app(RecordPooledStockLoss::class)->execute($this->material, 1, StockMovementReason::Discard))->toThrow(DomainException::class, 'Sammelbestand');
    });

    it('reverses a pooled document', function () {
        $receipt = receivePieces($this->pouch, 50);

        app(InventoryLedger::class)->reverse($receipt);

        expect(piecesOf($this->pouch))->toBe(0.0);
    });
});

describe('posting a batch', function () {
    beforeEach(function () {
        packWith($this->variant, $this->pouch, 1);
        packWith($this->variant, $this->label, 2);
    });

    it('draws the packaging in the same consumption document', function () {
        receivePieces($this->pouch, 100);
        receivePieces($this->label, 100);

        $batch = postedBatch('2026-12-04', $this->product, [$this->variant->id => 3], [$this->container->id => 300]);
        $entries = $batch->consumptionDocument->entries;

        expect($batch->status)->toBe(BatchStatus::Posted)
            ->and($batch->consumptionDocument->type)->toBe(StockDocumentType::ProductionIssue)
            ->and(StockDocument::where('type', StockDocumentType::ProductionIssue->value)->count())->toBe(1)
            ->and($entries->where('item_id', $this->pouch->id)->pluck('quantity')->all())->toBe(['-3.000', '3.000'])
            ->and($entries->where('item_id', $this->label->id)->pluck('quantity')->all())->toBe(['-6.000', '6.000'])
            ->and($entries->where('item_id', $this->pouch->id)->pluck('lot_id')->unique()->all())->toBe([null])
            ->and(piecesOf($this->pouch))->toBe(97.0)
            ->and(piecesOf($this->label))->toBe(94.0)
            ->and(containerOnHand($this->container))->toBe('1700.000');
    });

    it('sums the packaging of every output of the batch', function () {
        receivePieces($this->pouch, 100);
        receivePieces($this->label, 100);
        $large = Variant::createQuietly(['item_id' => Item::createFinishedGood('Blend A 250 g')->id, 'product_id' => $this->product->id, 'sku' => 'SKU-L', 'size' => 250]);
        packWith($large, $this->pouch, 1);

        postedBatch('2026-12-04', $this->product, [$this->variant->id => 2, $large->id => 4], [$this->container->id => 1200]);

        expect(piecesOf($this->pouch))->toBe(94.0)
            ->and(piecesOf($this->label))->toBe(96.0);
    });

    it('refuses the whole batch when packaging runs short, naming it', function () {
        receivePieces($this->pouch, 2);
        receivePieces($this->label, 100);

        $batch = app(CreateProductionBatch::class)->execute(productionRun(), $this->product, [new BatchOutputInput($this->variant->id, 3)]);
        app(AllocateContainersToBatch::class)->execute($batch, $this->material->id, [new AllocationInput($this->container->id, 300)]);
        app(ConfirmBatch::class)->execute($batch);

        expect(fn () => app(PostProductionBatch::class)->execute($batch->fresh()))
            ->toThrow(DomainException::class, 'Nicht genug Verpackung „Pouch S“: benötigt 3 Stk., im Lager 2 Stk.');

        expect($batch->fresh()->status)->toBe(BatchStatus::Confirmed)
            ->and(StockDocument::where('type', StockDocumentType::ProductionIssue->value)->count())->toBe(0)
            ->and(containerOnHand($this->container))->toBe('2000.000')
            ->and(piecesOf($this->pouch))->toBe(2.0);
    });

    it('puts the packaging back when the batch is reversed', function () {
        receivePieces($this->pouch, 10);
        receivePieces($this->label, 10);
        $batch = postedBatch('2026-12-04', $this->product, [$this->variant->id => 3], [$this->container->id => 300]);

        app(ReverseProductionBatch::class)->execute($batch);

        expect(piecesOf($this->pouch))->toBe(10.0)
            ->and(piecesOf($this->label))->toBe(10.0)
            ->and(containerOnHand($this->container))->toBe('2000.000');
    });
});

it('posts variants without packaging lines exactly as before', function () {
    $batch = postedBatch('2026-12-04', $this->product, [$this->variant->id => 3], [$this->container->id => 300]);

    expect($batch->consumptionDocument->entries->pluck('item_id')->unique()->values()->all())->toBe([$this->material->id])
        ->and($batch->consumptionDocument->entries)->toHaveCount(2);
});

describe('forecasting and reorder', function () {
    beforeEach(function () {
        packWith($this->variant, $this->pouch, 1);
    });

    it('reserves pieces of packaging for sold, unproduced units', function () {
        $this->variant->updateQuietly(['stock' => -4]);

        $reservations = app(OpenOrderReservations::class)->perItem();

        expect($reservations->get($this->pouch->id)->grams)->toEqual(4.0)
            ->and($reservations->get($this->pouch->id)->lines[0]['missing'])->toBe(4)
            ->and($reservations->get($this->material->id)->grams)->toEqual(400.0);
    });

    it('forecasts packaging usage from the ledger', function () {
        receivePieces($this->pouch, 100);
        postedBatch(now()->toDateString(), $this->product, [$this->variant->id => 5], [$this->container->id => 500]);

        app(ItemForecastService::class)->generate();

        expect(ItemForecast::query()->where('item_id', $this->pouch->id)->value('total_usage'))->toEqual(5.0);
    });

    it('lists packaging that cannot cover open orders, in pieces', function () {
        receivePieces($this->pouch, 2);
        $this->variant->updateQuietly(['stock' => -6]);

        expect(app(DepletionForecast::class)->materials()->pluck('item.id'))->toContain($this->pouch->id);

        Livewire::test(Reorder::class)
            ->assertSee('Pouch S')
            ->assertSee('Verpackung')
            ->assertSee('6 Stk.')
            ->assertSee('4 Stk. fehlen');
    });

    it('keeps packaging out of the organic mass balance', function () {
        receivePieces($this->pouch, 100);
        postedBatch('2026-12-04', $this->product, [$this->variant->id => 3], [$this->container->id => 300]);

        $rows = MassBalanceReport::between(null, null)->rows();

        expect($rows->pluck('itemId')->all())->toBe([$this->material->id])
            ->and(MassBalanceReport::between(null, null)->totals()['receipts'])->toBe(2000.0);
    });
});

<?php

use App\Domain\Catalog\Models\Item;
use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Reporting\Services\DashboardMetrics;
use App\Domain\Reporting\Services\OperationalStatusReport;
use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Stock\Actions\ReceivePooledStock;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Domain\Stock\Services\InventoryLedger;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Containers\Pages\EditContainer;
use App\Filament\Resources\Containers\Pages\ListContainers;
use App\Filament\Resources\Items\Pages\EditItem;
use App\Filament\Resources\StockDocuments\Pages\ListStockDocuments;
use App\Filament\Resources\StockDocuments\Pages\ViewStockDocument;
use App\Filament\Resources\StockDocuments\RelationManagers\LedgerEntriesRelationManager;
use App\Filament\Resources\StockDocuments\StockDocumentResource;
use App\Filament\Widgets\CriticalReorderWidget;
use App\Filament\Widgets\DailyPulseWidget;
use App\Filament\Widgets\OpenProductionRunsWidget;
use App\Filament\Widgets\OrderChart;
use App\Filament\Widgets\StockFlowChart;
use App\Models\Order;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-05 09:00:00');
    $this->actingAs(operatorUser());

    $this->material = materialNamed('Material A');
    $this->container = stockedContainer($this->material, 'A-1', 2000);
    $this->receipt = StockDocument::query()->where('type', StockDocumentType::Receipt->value)->sole();
    $this->loss = app(RecordStockLoss::class)->execute($this->container, 120, StockMovementReason::Spillage, actor: operatorUser(), actorSource: ActorSource::Mcp, note: 'Verschüttet beim Umfüllen');
});

describe('Buchungsjournal', function () {
    it('lists every document, newest first, with a net quantity summary', function () {
        Livewire::test(ListStockDocuments::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$this->loss, $this->receipt], inOrder: true)
            ->assertSee($this->loss->document_number)
            ->assertSee('Verlust')
            ->assertSee('Eingang')
            ->assertSee('−120 g')
            ->assertSee('+2.000 g')
            ->assertSee('Verschüttet beim Umfüllen');
    });

    it('filters by type, reason, source, item and period', function () {
        $other = materialNamed('Material B');
        $otherReceipt = stockedContainer($other, 'B-1', 500);
        $otherDocument = StockDocument::query()->where('reference_type', $otherReceipt->delivery->getMorphClass())->where('reference_id', $otherReceipt->delivery_id)->sole();

        Livewire::test(ListStockDocuments::class)
            ->filterTable('type', StockDocumentType::Loss->value)
            ->assertCanSeeTableRecords([$this->loss])
            ->assertCanNotSeeTableRecords([$this->receipt, $otherDocument])
            ->resetTableFilters()
            ->filterTable('reason', StockMovementReason::Spillage->value)
            ->assertCanSeeTableRecords([$this->loss])
            ->assertCanNotSeeTableRecords([$this->receipt])
            ->resetTableFilters()
            ->filterTable('actor_source', ActorSource::Mcp->value)
            ->assertCanSeeTableRecords([$this->loss])
            ->assertCanNotSeeTableRecords([$this->receipt])
            ->resetTableFilters()
            ->filterTable('item', $other->id)
            ->assertCanSeeTableRecords([$otherDocument])
            ->assertCanNotSeeTableRecords([$this->loss, $this->receipt])
            ->resetTableFilters()
            ->filterTable('period', ['from' => '2026-12-06'])
            ->assertCanNotSeeTableRecords([$this->loss, $this->receipt]);
    });

    it('is strictly read-only', function () {
        expect(array_keys(StockDocumentResource::getPages()))->toBe(['index', 'view'])
            ->and(StockDocumentResource::canCreate())->toBeFalse()
            ->and(StockDocumentResource::canEdit($this->loss))->toBeFalse()
            ->and(StockDocumentResource::canDelete($this->loss))->toBeFalse()
            ->and(operatorUser()->can('update', $this->loss))->toBeFalse();

        Livewire::test(ViewStockDocument::class, ['record' => $this->loss->id])
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete');
    });

    it('shows a document with its reference and every entry', function () {
        Livewire::test(ViewStockDocument::class, ['record' => $this->loss->id])
            ->assertOk()
            ->assertSee("Beleg {$this->loss->document_number}")
            ->assertSee('Verschüttet')
            ->assertSee("Gebinde #{$this->container->id} · Charge A-1")
            ->assertSee('Lager')
            ->assertSee('Verlust / Ausschuss')
            ->assertSee('−120 g')
            ->assertSee('+120 g')
            ->assertSee('MCP');
    });

    it('links a reversal and the document it reverses both ways', function () {
        $reversal = app(InventoryLedger::class)->reverse($this->loss);

        Livewire::test(ViewStockDocument::class, ['record' => $this->loss->id])
            ->assertSee('Storniert durch')
            ->assertSee($reversal->document_number);

        Livewire::test(ViewStockDocument::class, ['record' => $reversal->id])
            ->assertSee('Storniert Beleg')
            ->assertSee($this->loss->document_number);
    });
});

describe('Buchungen on a container and an item', function () {
    it('lists the container\'s internal movements, newest first, linked to their documents', function () {
        $entries = StockLedgerEntry::query()
            ->where('container_id', $this->container->id)
            ->whereHas('location', fn ($location) => $location->where('type', LocationType::Internal->value))
            ->orderByDesc('id')
            ->get();

        Livewire::test(LedgerEntriesRelationManager::class, ['ownerRecord' => $this->container, 'pageClass' => EditContainer::class])
            ->assertOk()
            ->assertCanSeeTableRecords($entries, inOrder: true)
            ->assertCountTableRecords(2)
            ->assertSee($this->loss->document_number)
            ->assertSee('−120 g')
            ->assertSee('+2.000 g');
    });

    it('lists an item\'s movements across its containers', function () {
        $second = stockedContainer($this->material, 'A-2', 500);
        $foreign = stockedContainer(materialNamed('Material B'), 'B-1', 300);

        Livewire::test(LedgerEntriesRelationManager::class, ['ownerRecord' => $this->material, 'pageClass' => EditItem::class])
            ->assertOk()
            ->assertCountTableRecords(3)
            ->assertSee('+500 g')
            ->assertDontSee('+300 g');

        expect($second->exists && $foreign->exists)->toBeTrue();
    });

    it('lists pooled packaging movements in pieces', function () {
        $pouch = Item::createPackaging('Pouch S');
        app(ReceivePooledStock::class)->execute($pouch, 250);

        Livewire::test(LedgerEntriesRelationManager::class, ['ownerRecord' => $pouch, 'pageClass' => EditItem::class])
            ->assertCountTableRecords(1)
            ->assertSee('+250 Stk.');
    });

    it('is shown on the edit pages', function () {
        Livewire::test(EditContainer::class, ['record' => $this->container->id])
            ->assertOk()
            ->assertSeeLivewire(LedgerEntriesRelationManager::class);

        Livewire::test(EditItem::class, ['record' => $this->material->id])
            ->assertOk()
            ->assertSeeLivewire(LedgerEntriesRelationManager::class);
    });
});

describe('lot status on Gebinde', function () {
    it('flags quarantined and blocked containers and filters by them', function () {
        $held = receivedOn('2026-11-03', [[$this->material, 'Q-1', 500]], inspection: ['approved' => false])->first();
        $blocked = stockedContainer($this->material, 'X-1', 500);
        app(BlockLot::class)->execute($blocked->lot, 'Fremdkörper');

        Livewire::test(ListContainers::class)
            ->assertSee('In Prüfung')
            ->assertSee('Gesperrt')
            ->assertTableColumnStateSet('lot.status', null, $this->container)
            ->filterTable('lot_status', 'blocked')
            ->assertCanSeeTableRecords([$blocked])
            ->assertCanNotSeeTableRecords([$held, $this->container])
            ->filterTable('lot_status', 'quality_inspection')
            ->assertCanSeeTableRecords([$held])
            ->assertCanNotSeeTableRecords([$blocked, $this->container]);
    });

    it('filters expired and soon expiring containers', function () {
        $expired = stockedContainer($this->material, 'E-1', 100);
        $expired->update(['bestbefore' => '2026-11-30']);
        $soon = stockedContainer($this->material, 'S-1', 100);
        $soon->update(['bestbefore' => '2026-12-20']);

        Livewire::test(ListContainers::class)
            ->filterTable('expiry', 'expired')
            ->assertCanSeeTableRecords([$expired])
            ->assertCanNotSeeTableRecords([$soon, $this->container])
            ->filterTable('expiry', 'soon')
            ->assertCanSeeTableRecords([$soon])
            ->assertCanNotSeeTableRecords([$expired, $this->container]);
    });
});

/**
 * One of everything the briefing reports: a failed Billbee push, a delivery
 * waiting for inspection, a blocked lot, an expired and a soon expiring
 * container, a material short for open orders and an open run.
 */
function seedOperationalAlerts(): array
{
    $material = test()->material;
    $product = publishedProduct('Blend A', [$material->id => 100]);
    $variant = $product->variants->first();
    $batch = postedBatch('2026-12-04', $product, [$variant->id => 2], [test()->container->id => 200]);
    $output = $batch->outputs->first();

    IntegrationOutbox::create([
        'idempotency_key' => IntegrationOutbox::stockPushKey($output->id),
        'type' => IntegrationOutbox::TYPE_BILLBEE_STOCK_PUSH,
        'status' => OutboxStatus::NeedsReview,
        'payload' => ['batch_output_id' => $output->id, 'variant_id' => $variant->id, 'quantity' => 2],
        'last_error' => 'Timeout',
    ]);

    $held = receivedOn('2026-11-03', [[$material, 'Q-1', 500]], inspection: ['approved' => false])->first();
    $blocked = stockedContainer($material, 'X-1', 500);
    app(BlockLot::class)->execute($blocked->lot, 'Fremdkörper');

    StockContainer::query()->whereKey(test()->container->id)->update(['bestbefore' => '2026-12-01']);
    StockContainer::query()->whereKey($held->id)->update(['bestbefore' => '2026-12-20']);

    $short = materialNamed('Material S');
    stockedContainer($short, 'S-1', 100);
    productVariant('Product S', [$short->id => 100], size: 100, stock: -3);

    $run = productionRun('2026-12-05');
    app(CreateProductionBatch::class)->execute($run, $product, [new BatchOutputInput($variant->id, 1)]);

    return ['batch' => $batch, 'held' => $held, 'blocked' => $blocked, 'short' => $short, 'run' => $run];
}

describe('operational status', function () {
    it('reports every kind of alert', function () {
        $seed = seedOperationalAlerts();
        $status = app(OperationalStatusReport::class)->build();

        expect($status->failedUploads)->toHaveCount(1)
            ->and($status->failedUploads[0]['status'])->toBe(OutboxStatus::NeedsReview)
            ->and($status->failedUploads[0]['bottle_id'])->toBe($seed['batch']->bottle_id)
            ->and($status->failedUploads[0]['product'])->toBe('Blend A')
            ->and($status->failedUploads[0]['error'])->toBe('Timeout')
            ->and($status->quarantine)->toBe(['containers' => 2, 'awaiting_inspection' => 1, 'delivery_ids' => [$seed['held']->delivery_id], 'blocked_lots' => 1])
            ->and($status->expiredCount())->toBe(1)
            ->and($status->expiringSoonCount())->toBe(1)
            ->and(collect($status->criticalItems)->pluck('item_id')->all())->toContain($seed['short']->id)
            ->and(collect($status->criticalItems)->firstWhere('item_id', $seed['short']->id)['shortfall'])->toBe(200.0)
            ->and($status->openRuns)->toHaveCount(1)
            ->and($status->openRuns[0])->toMatchArray(['bottle_id' => $seed['run']->id, 'posted' => 0, 'total' => 1])
            ->and($status->hasAlerts())->toBeTrue();
    });

    it('reports nothing for a calm day', function () {
        $status = app(OperationalStatusReport::class)->build();

        expect($status->hasAlerts())->toBeFalse()
            ->and($status->openRuns)->toBe([]);
    });

    it('runs a fixed number of queries however much there is', function () {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(OperationalStatusReport::class)->build();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        seedOperationalAlerts();
        $before = $count();

        foreach (range(1, 4) as $i) {
            $material = materialNamed("Material N{$i}");
            stockedContainer($material, "N-{$i}", 100)->update(['bestbefore' => '2026-11-01']);
            productVariant("Product N{$i}", [$material->id => 100], stock: -5);
            receivedOn('2026-11-04', [[$material, "NQ-{$i}", 50]], inspection: ['approved' => false]);
        }

        expect($count())->toBe($before);
    });
});

describe('dashboard metrics', function () {
    it('counts paid, unshipped orders and their positions', function () {
        $variant = productVariant('Product A', [$this->material->id => 100]);
        dashboardOrder('1', $variant, paid: true, shipped: false);
        dashboardOrder('2', $variant, paid: true, shipped: false, positions: 2);
        dashboardOrder('3', $variant, paid: true, shipped: true);
        dashboardOrder('4', $variant, paid: false, shipped: false);
        dashboardOrder('5', $variant, paid: true, shipped: false, daysAgo: 45);

        $orders = app(DashboardMetrics::class)->openOrders();

        expect($orders['orders'])->toBe(2)
            ->and($orders['positions'])->toBe(3)
            ->and($orders['daily'])->toHaveCount(7)
            ->and($orders['daily'][6])->toBe(3);
    });

    it('sums this week\'s raw-material consumption against last week, net of reversals', function () {
        $product = publishedProduct('Blend A', [$this->material->id => 100]);
        $variant = $product->variants->first();
        postedBatch('2026-12-04', $product, [$variant->id => 3], [$this->container->id => 300]);
        postedBatch('2026-11-26', $product, [$variant->id => 2], [$this->container->id => 200]);
        $reversed = postedBatch('2026-12-03', $product, [$variant->id => 1], [$this->container->id => 100]);
        app(InventoryLedger::class)->reverse($reversed->consumptionDocument);

        $production = app(DashboardMetrics::class)->production();

        expect($production['grams'])->toBe(300.0)
            ->and($production['previous_grams'])->toBe(200.0)
            ->and($production['batches'])->toBe(3)
            ->and($production['daily'])->toHaveCount(7)
            ->and($production['daily'][5])->toBe(300.0);
    });

    it('reports weekly consumption and receipts, leaving packaging out', function () {
        $product = publishedProduct('Blend A', [$this->material->id => 100]);
        postedBatch('2026-12-04', $product, [$product->variants->first()->id => 3], [$this->container->id => 300]);
        app(ReceivePooledStock::class)->execute(Item::createPackaging('Pouch S'), 500);

        $flow = app(DashboardMetrics::class)->stockFlow(8);

        expect($flow['labels'])->toHaveCount(8)
            ->and($flow['labels'][7])->toBe('KW 49')
            ->and($flow['consumption'][7])->toBe(300.0)
            ->and(array_sum($flow['receipts']))->toBe(2000.0);
    });
});

describe('dashboard', function () {
    it('greets in the local dialect and offers the three starting points', function () {
        Livewire::test(Dashboard::class)
            ->assertOk()
            ->assertSee('Guddn Moarn, Operator!')
            ->assertActionExists('newDelivery')
            ->assertActionExists('planProduction')
            ->assertActionExists('stocktake');
    });

    it('shows a calm pulse when nothing is open', function () {
        Livewire::test(DailyPulseWidget::class)
            ->assertOk()
            ->assertSee('Offene Bestellungen')
            ->assertSee('Alles versendet')
            ->assertSee('Alles gedeckt')
            ->assertSee('Produktion (7 Tage)')
            ->assertSee('Alles im grünen Bereich');
    });

    it('raises real blockers in the hint stat, ahead of best-before chores', function () {
        $seed = seedOperationalAlerts();

        Livewire::test(DailyPulseWidget::class)
            ->assertSee('Lager & Hinweise')
            ->assertSee('3 Probleme')
            ->assertSee('1 Billbee')
            ->assertSee('1 gesperrt')
            ->assertSee('1 in Prüfung')
            ->assertSee('1 MHD abgelaufen')
            ->assertSee("bottles/{$seed['batch']->bottle_id}/recipes", escape: false)
            ->assertDontSee('Alles im grünen Bereich');
    });

    it('keeps best-before hints calm when nothing blocks work', function () {
        $this->container->update(['bestbefore' => '2026-11-01']);

        Livewire::test(DailyPulseWidget::class)
            ->assertSee('1 Hinweis')
            ->assertSee('1 MHD abgelaufen')
            ->assertSee('filters%5Bexpiry%5D%5Bvalue%5D=expired', escape: false);
    });

    it('counts variants still to produce', function () {
        $variant = productVariant('Product A', [$this->material->id => 100], size: 100, stock: -4);
        dashboardOrder('9', $variant, paid: true, shipped: false);

        Livewire::test(DailyPulseWidget::class)
            ->assertSee('1 Variante')
            ->assertSee('Rohstoffbedarf');
    });

    it('lists the five newest active runs on one line each', function () {
        $seed = seedOperationalAlerts();
        $product = $seed['batch']->product;
        $variantId = $seed['batch']->outputs->first()->variant_id;
        $others = collect(['B', 'C', 'D'])->map(fn (string $letter) => publishedProduct("Product {$letter}", [$this->material->id => 100]));
        $busy = productionRun('2026-12-06');
        app(CreateProductionBatch::class)->execute($busy, $product, [new BatchOutputInput($variantId, 1)]);
        $others->each(fn ($other) => app(CreateProductionBatch::class)->execute($busy, $other, [new BatchOutputInput($other->variants->first()->id, 1)]));
        $busy->updateQuietly(['description' => null]);
        $runs = collect(range(1, 5))->map(function (int $day) use ($product, $variantId) {
            $run = productionRun("2026-11-0{$day}");
            app(CreateProductionBatch::class)->execute($run, $product, [new BatchOutputInput($variantId, 1)]);

            return $run;
        });

        Livewire::test(OpenProductionRunsWidget::class)
            ->assertOk()
            ->assertSee('Aktive Abfüllungen')
            ->assertCanSeeTableRecords([$busy, $seed['run']], inOrder: true)
            ->assertCanSeeTableRecords($runs->slice(2))
            ->assertCanNotSeeTableRecords($runs->take(2))
            ->assertTableColumnStateSet('description', 'Blend A, Product B +2', $busy)
            ->assertTableColumnStateSet('progress', '0/4', $busy)
            ->assertTableActionExists('recipes');
    });

    it('points to the production plan when no run is open', function () {
        Livewire::test(OpenProductionRunsWidget::class)
            ->assertSee('Keine offenen Abfüllungen')
            ->assertSee('Notwendige Abfüllungen');
    });

    it('lists what runs out next, however far off', function () {
        $seed = seedOperationalAlerts();
        $later = materialNamed('Material L');
        stockedContainer($later, 'L-1', 6000);
        forecastFor($later->id, 100);

        Livewire::test(CriticalReorderWidget::class)
            ->assertSee('Als Nächstes knapp')
            ->assertSee('Material S')
            ->assertSee('Reicht nicht')
            ->assertSee('200 g fehlen')
            ->assertSee('Material L')
            ->assertSee('6 kg')
            ->assertSee('03.02.2027')
            ->assertSee("items/{$seed['short']->id}/edit", escape: false)
            ->assertSee('Alle');

        expect($seed['short']->exists)->toBeTrue();
    });

    it('says so when nothing is forecast to run short', function () {
        Livewire::test(CriticalReorderWidget::class)
            ->assertSee('Nichts wird in absehbarer Zeit knapp');
    });

    it('charts orders and the weekly stock flow', function () {
        Livewire::test(OrderChart::class)->assertOk()->assertSee('Bestellungen (14 Tage)');
        Livewire::test(StockFlowChart::class)->assertOk()->assertSee('Verbrauch &amp; Eingang (8 Wochen)', escape: false);
    });
});

/**
 * An order of one variant, paid and shipped as asked, dated today (or $daysAgo days earlier).
 */
function dashboardOrder(string $number, Variant $variant, bool $paid, bool $shipped, int $positions = 1, int $daysAgo = 0): Order
{
    $when = now()->subDays($daysAgo);

    $order = Order::create([
        'billbee_id' => "BB-{$number}",
        'order_number' => $number,
        'date' => $when,
        'paid_at' => $paid ? $when : null,
        'shipped_at' => $shipped ? $when : null,
        'total' => 10,
        'currency' => 'EUR',
        'status' => 3,
    ]);

    foreach (range(1, $positions) as $position) {
        $order->positions()->create(['variant_id' => $variant->id, 'billbee_id' => "BBP-{$number}-{$position}", 'quantity' => 1, 'price' => 5, 'tax_percent' => 7]);
    }

    return $order;
}

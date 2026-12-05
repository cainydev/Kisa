<?php

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Support\PooledStock;
use App\Domain\Stock\Support\Thousandths;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Inventur;
use App\Filament\Pages\Mengenfluss;
use App\Filament\Pages\PrintLabels;
use App\Filament\Pages\Status;
use App\Filament\Pages\Warenweg;
use App\Filament\Resources\BioInspectors\Pages\ManageBioInspectors;
use App\Filament\Resources\Bottles\Pages\EditBottle;
use App\Filament\Resources\Bottles\Pages\ListBottles;
use App\Filament\Resources\Containers\Pages\EditContainer;
use App\Filament\Resources\Containers\Pages\ListContainers;
use App\Filament\Resources\Deliveries\Pages\EditDelivery;
use App\Filament\Resources\Deliveries\Pages\ListDeliveries;
use App\Filament\Resources\Items\Pages\CreateItem;
use App\Filament\Resources\Items\Pages\EditItem;
use App\Filament\Resources\Items\Pages\ListItems;
use App\Filament\Resources\Labels\Pages\ListLabels;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\ProductTypes\Pages\ManageProductTypes;
use App\Filament\Resources\StockDocuments\Pages\ListStockDocuments;
use App\Filament\Resources\StockDocuments\Pages\ViewStockDocument;
use App\Filament\Resources\Suppliers\Pages\ListSuppliers;
use App\Filament\Widgets\CriticalReorderWidget;
use App\Filament\Widgets\DailyPulseWidget;
use App\Filament\Widgets\NecessaryBottle;
use App\Filament\Widgets\NextBottles;
use App\Filament\Widgets\OpenProductionRunsWidget;
use App\Filament\Widgets\Reorder;
use App\Filament\Widgets\StockFlowChart;
use App\Models\Order;
use App\Models\Supplier;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Every admin page and core widget boots and renders against a small but
 * complete data set: a material in stock, a published blend and a posted batch.
 */
beforeEach(function () {
    $this->actingAs(operatorUser());

    $this->material = materialNamed('Material A');
    $this->product = publishedProduct('Blend A', [$this->material->id => 100]);
    $this->variant = $this->product->variants->first();
    $this->container = stockedContainer($this->material, 'A-1', 2500);
    $this->batch = postedBatch('2026-12-04', $this->product, [$this->variant->id => 3], [$this->container->id => 300]);
});

describe('raw materials', function () {
    it('lists materials with live stock, open containers and recipe usage', function () {
        Livewire::test(ListItems::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$this->material])
            ->assertTableColumnStateSet('on_hand', '2200.000', $this->material)
            ->assertTableColumnStateSet('open_containers_count', 1, $this->material)
            ->assertTableColumnStateSet('active_recipes_count', 1, $this->material);
    });

    it('lists raw materials only, not finished goods', function () {
        Livewire::test(ListItems::class)
            ->assertCanNotSeeTableRecords([$this->variant->item]);
    });

    it('creates a raw material with its default supplier', function () {
        $supplier = Supplier::factory()->create();

        Livewire::test(CreateItem::class)
            ->fillForm(['name' => 'Material Z', 'full_name' => 'Material Z geschnitten', 'default_supplier_id' => $supplier->id])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('items', ['name' => 'Material Z', 'type' => 'raw_material', 'default_supplier_id' => $supplier->id]);
    });

    it('renders the edit page', function () {
        Livewire::test(EditItem::class, ['record' => $this->material->id])
            ->assertOk()
            ->assertSchemaStateSet(['name' => 'Material A'])
            ->assertActionHidden('receivePooled');
    });
});

describe('packaging', function () {
    beforeEach(function () {
        $this->pouch = Item::createPackaging('Pouch S');
    });

    it('keeps raw materials as the default tab and lists packaging on its own', function () {
        Livewire::test(ListItems::class)
            ->assertCanSeeTableRecords([$this->material])
            ->assertCanNotSeeTableRecords([$this->pouch])
            ->set('activeTab', 'packaging')
            ->assertCanSeeTableRecords([$this->pouch])
            ->assertCanNotSeeTableRecords([$this->material])
            ->assertSee('0 Stk.');
    });

    it('creates a packaging item counted in pieces', function () {
        Livewire::test(CreateItem::class)
            ->fillForm(['type' => ItemType::Packaging->value, 'name' => 'Label S'])
            ->call('create')
            ->assertHasNoFormErrors();

        $label = Item::query()->where('name', 'Label S')->sole();

        expect($label->type)->toBe(ItemType::Packaging)
            ->and($label->base_unit)->toBe(UnitOfMeasure::Piece)
            ->and($label->isPooled())->toBeTrue();
    });

    it('books receipts, losses and corrections from the edit page', function () {
        Livewire::test(EditItem::class, ['record' => $this->pouch->id])
            ->assertOk()
            ->callAction('receivePooled', ['quantity' => 200, 'occurred_at' => now()])
            ->assertNotified('Zugang gebucht')
            ->callAction('recordPooledLoss', ['quantity' => 5, 'reason' => 'discard'])
            ->assertNotified('Verlust gebucht')
            ->callAction('adjustPooled', ['counted' => 190])
            ->assertNotified('Bestand korrigiert');

        expect(PooledStock::onHand($this->pouch) / Thousandths::SCALE)->toEqual(190);
        expectLedgerReconciles();
    });

    it('saves the packaging a variant uses per unit', function () {
        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->assertOk()
            ->set('data.variants', [
                "record-{$this->variant->id}" => [
                    'sku' => $this->variant->sku,
                    'size' => $this->variant->size,
                    'packagingLines' => [
                        'new' => ['item_id' => $this->pouch->id, 'quantity_per_unit' => 2],
                    ],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->variant->packagingLines()->sole())
            ->item_id->toBe($this->pouch->id)
            ->quantity_per_unit->toBe('2.000');
    });
});

describe('resource pages', function () {
    it('renders the container pages', function () {
        Livewire::test(ListContainers::class)->assertOk()->assertCanSeeTableRecords([$this->container]);
        Livewire::test(EditContainer::class, ['record' => $this->container->id])->assertOk()->assertSee('2.200');
    });

    it('renders the delivery pages', function () {
        Livewire::test(ListDeliveries::class)->assertOk()->assertCanSeeTableRecords([$this->container->delivery]);
        Livewire::test(EditDelivery::class, ['record' => $this->container->delivery_id])->assertOk();
    });

    it('falls back to the product names when a run stored no description', function () {
        $this->batch->bottle->forceFill(['description' => null])->saveQuietly();

        Livewire::test(ListBottles::class)
            ->assertTableColumnStateSet('description', 'Blend A', $this->batch->bottle)
            ->searchTable('Blend')
            ->assertCanSeeTableRecords([$this->batch->bottle]);
    });

    it('renders the production run pages', function () {
        Livewire::test(ListBottles::class)->assertOk()->assertCanSeeTableRecords([$this->batch->bottle]);
        Livewire::test(EditBottle::class, ['record' => $this->batch->bottle_id])->assertOk();
    });

    it('renders the product pages', function () {
        Livewire::test(ListProducts::class)->assertOk()->assertCanSeeTableRecords([$this->product]);
        Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertOk();
    });

    it('renders the master data pages', function () {
        Livewire::test(ListSuppliers::class)->assertOk();
        Livewire::test(ManageBioInspectors::class)->assertOk();
        Livewire::test(ManageProductTypes::class)->assertOk();
        Livewire::test(ListLabels::class)->assertOk();
    });
});

describe('navigation', function () {
    it('groups every item under one enum-backed group per section', function () {
        $groups = collect(Filament::getNavigation())->map(fn ($group): ?string => $group->getLabel());

        expect($groups->filter()->duplicates()->all())->toBe([])
            ->and($groups->all())->toContain('Bestand', 'Produkte', 'Metadaten');

        $stock = collect(Filament::getNavigation())->first(fn ($group): bool => $group->getLabel() === 'Bestand');

        expect(collect($stock->getItems())->map(fn ($item): string => $item->getLabel())->values()->all())
            ->toBe(['Abfüllungen', 'Rohstoffe', 'Gebinde', 'Lieferungen', 'Inventur']);
    });
});

describe('custom pages', function () {
    it('renders the mass balance', function () {
        Livewire::test(Mengenfluss::class)
            ->assertOk()
            ->assertSee('Material A')
            ->assertSee('Endbestand');
    });

    it('renders the trace of a lot number', function () {
        Livewire::withQueryParams(['type' => 'charge', 'charge' => 'A-1'])
            ->test(Warenweg::class)
            ->assertOk()
            ->assertSee('Übersicht der angezeigten Daten');
    });

    it('renders the trace of a material', function () {
        Livewire::withQueryParams(['type' => 'item', 'entityId' => $this->material->id])
            ->test(Warenweg::class)
            ->assertOk()
            ->assertSee('Übersicht der angezeigten Daten');
    });

    it('renders the stocktake page', function () {
        Livewire::test(Inventur::class)
            ->assertOk()
            ->assertSee('Material A')
            ->assertSee('A-1');
    });

    it('renders the ledger journal and a document', function () {
        $document = StockDocument::query()->latest('id')->firstOrFail();

        Livewire::test(ListStockDocuments::class)->assertOk()->assertCanSeeTableRecords([$document]);
        Livewire::test(ViewStockDocument::class, ['record' => $document->id])->assertOk()->assertSee($document->document_number);
    });

    it('renders the rebuilt dashboard', function () {
        Livewire::test(Dashboard::class)->assertOk()->assertSee('Guddn');
        Livewire::test(DailyPulseWidget::class)->assertOk();
        Livewire::test(StockFlowChart::class)->assertOk();
        Livewire::test(OpenProductionRunsWidget::class)->assertOk();
        Livewire::test(CriticalReorderWidget::class)->assertOk();
    });

    it('renders label printing and the status page', function () {
        Livewire::test(PrintLabels::class)->assertOk();
        Livewire::test(Status::class)->assertOk();
    });
});

describe('widgets', function () {
    beforeEach(function () {
        // Two units sold beyond stock; the posted batch already reached
        // Billbee, and one more unit is in a draft batch.
        $this->batch->outputs->each->update(['uploaded_to_external' => true]);
        $this->variant->updateQuietly(['stock' => -2]);
        $order = Order::create([
            'billbee_id' => 'BB-1',
            'order_number' => '1001',
            'date' => now(),
            'paid_at' => now(),
            'total' => 10,
            'currency' => 'EUR',
            'status' => 3,
        ]);
        $order->positions()->create(['variant_id' => $this->variant->id, 'billbee_id' => 'BBP-1', 'quantity' => 2, 'price' => 5, 'tax_percent' => 7]);
        app(CreateProductionBatch::class)->execute(productionRun(), $this->product, [new BatchOutputInput($this->variant->id, 1)]);
    });

    it('renders the reorder table', function () {
        Livewire::test(Reorder::class)->assertOk()->assertSee('Material A');
    });

    it('renders the necessary production with units already in work', function () {
        Livewire::test(NecessaryBottle::class)
            ->assertOk()
            ->assertSee('Blend A')
            ->assertSee('+1 in Arbeit');
    });

    it('renders the next production suggestions', function () {
        Livewire::test(NextBottles::class)->assertOk();
    });
});

<?php

use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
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
use App\Filament\Resources\Suppliers\Pages\ListSuppliers;
use App\Filament\Widgets\NecessaryBottle;
use App\Filament\Widgets\NextBottles;
use App\Filament\Widgets\Reorder;
use App\Models\Order;
use App\Models\Supplier;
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
            ->assertSchemaStateSet(['name' => 'Material A']);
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

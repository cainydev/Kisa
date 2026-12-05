<?php

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Models\StockContainer;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\CloseContainersTool;
use App\Mcp\Tools\CreateCertificateTool;
use App\Mcp\Tools\CreateControlBodyTool;
use App\Mcp\Tools\CreateDeliveryTool;
use App\Mcp\Tools\CreateItemTool;
use App\Mcp\Tools\CreateProductTool;
use App\Mcp\Tools\CreateSupplierTool;
use App\Mcp\Tools\FindContainerByLotTool;
use App\Mcp\Tools\FindContainersByItemTool;
use App\Mcp\Tools\GetDeliveryTool;
use App\Mcp\Tools\GetItemTool;
use App\Mcp\Tools\ListControlBodiesTool;
use App\Mcp\Tools\ListItemsTool;
use App\Mcp\Tools\ListSuppliersTool;
use App\Mcp\Tools\RequestUploadUrlTool;
use App\Models\BioInspector;
use App\Models\Certificate;
use App\Models\Delivery;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Supplier;
use App\Models\User;

beforeEach(function () {
    User::create([
        'name' => 'Operator',
        'email' => 'operator@example.test',
        'password' => bcrypt('secret'),
    ]);
});

/**
 * An open container of the material with the given stock booked.
 */
function openContainer(Item $material, string $charge, int $grams = 1000): StockContainer
{
    return receivedOn('2026-04-01', [[$material, $charge, $grams]])->first();
}

describe('items', function () {
    it('lists materials with their live stock and supplier', function () {
        $supplier = Supplier::factory()->create(['shortname' => 'Alpha Supply']);
        $material = Item::factory()->create(['name' => 'Material A', 'default_supplier_id' => $supplier->id]);
        openContainer($material, 'L-1', 2500);

        KisServer::tool(ListItemsTool::class, [])
            ->assertOk()
            ->assertSee('Material A')
            ->assertSee('2.50 kg')
            ->assertSee('Alpha Supply');
    });

    it('resolves a material by name', function () {
        Item::factory()->create(['name' => 'Material H', 'full_name' => 'Material H Leaves']);

        KisServer::tool(GetItemTool::class, ['item' => 'Material H'])
            ->assertOk()
            ->assertSee('Material H Leaves');
    });

    it('errors clearly when the material is not found', function () {
        KisServer::tool(GetItemTool::class, ['item' => 'Nichtvorhanden'])
            ->assertHasErrors();
    });

    it('creates a material and links its default supplier', function () {
        $supplier = Supplier::factory()->create(['shortname' => 'Beta Supply']);

        KisServer::tool(CreateItemTool::class, [
            'name' => 'Material C',
            'full_name' => 'Material C Leaves',
            'supplier' => 'Beta Supply',
        ])->assertOk()->assertSee('Material C');

        $this->assertDatabaseHas('items', ['name' => 'Material C', 'full_name' => 'Material C Leaves', 'default_supplier_id' => $supplier->id, 'type' => 'raw_material']);
    });

    it('rejects a duplicate material', function () {
        Item::factory()->create(['name' => 'Material D']);

        KisServer::tool(CreateItemTool::class, ['name' => 'Material D'])
            ->assertHasErrors();
    });

    it('errors on an unknown supplier without writing the material', function () {
        KisServer::tool(CreateItemTool::class, ['name' => 'Material I', 'supplier' => 'DoesNotExist'])
            ->assertHasErrors();

        $this->assertDatabaseMissing('items', ['name' => 'Material I']);
    });
});

describe('suppliers', function () {
    it('shows the current control body for each supplier', function () {
        $inspector = BioInspector::factory()->create(['label' => 'DE-ÖKO-001']);
        $supplier = Supplier::factory()->create(['shortname' => 'Alpha Supply']);
        Certificate::factory()->for($supplier)->create([
            'bio_inspector_id' => $inspector->id,
            'valid_from' => now()->subMonth(),
            'valid_until' => now()->addYear(),
            'issued_at' => now()->subMonth(),
        ]);

        KisServer::tool(ListSuppliersTool::class, [])
            ->assertOk()
            ->assertSee('Alpha Supply')
            ->assertSee('DE-ÖKO-001');
    });

    it('persists a new supplier', function () {
        KisServer::tool(CreateSupplierTool::class, [
            'company' => 'Test Supply GmbH',
            'shortname' => 'Testkr',
        ])->assertOk();

        $this->assertDatabaseHas('suppliers', ['shortname' => 'Testkr']);
    });
});

describe('control bodies', function () {
    it('shows the code, company and country', function () {
        BioInspector::factory()->create([
            'label' => 'DE-ÖKO-021',
            'company' => 'Grünstempel Ökoprüfstelle e.V.',
            'country' => 'DE',
        ]);

        KisServer::tool(ListControlBodiesTool::class, [])
            ->assertOk()
            ->assertSee('DE-ÖKO-021')
            ->assertSee('Grünstempel Ökoprüfstelle e.V.')
            ->assertSee('Deutschland');
    });

    it('persists a new control body', function () {
        KisServer::tool(CreateControlBodyTool::class, [
            'oeko_code' => 'DE-ÖKO-013',
            'company' => 'QC&I GmbH',
            'country' => 'DE',
        ])->assertOk();

        $this->assertDatabaseHas('bio_inspectors', [
            'label' => 'DE-ÖKO-013',
            'company' => 'QC&I GmbH',
            'country' => 'DE',
        ]);
    });

    it('rejects a duplicate öko-code regardless of casing', function () {
        BioInspector::factory()->create(['label' => 'DE-ÖKO-013']);

        KisServer::tool(CreateControlBodyTool::class, [
            'oeko_code' => 'de-öko-013',
            'company' => 'QC&I GmbH',
            'country' => 'DE',
        ])->assertSee('already exists');

        expect(BioInspector::where('label', 'DE-ÖKO-013')->count())->toBe(1);
    });

    it('rejects an unknown country', function () {
        KisServer::tool(CreateControlBodyTool::class, [
            'oeko_code' => 'XX-ÖKO-999',
            'company' => 'Nowhere GmbH',
            'country' => 'ZZ',
        ])->assertHasErrors();

        $this->assertDatabaseMissing('bio_inspectors', ['label' => 'XX-ÖKO-999']);
    });
});

describe('document uploads', function () {
    it('returns a signed url for a delivery invoice', function () {
        $delivery = Delivery::factory()->for(Supplier::factory())->create();

        KisServer::tool(RequestUploadUrlTool::class, [
            'target_type' => 'delivery',
            'target' => (string) $delivery->id,
            'collection' => 'invoice',
        ])
            ->assertOk()
            ->assertSee('/api/uploads/delivery/'.$delivery->id.'/invoice')
            ->assertSee('signature=');
    });

    it('resolves a certificate by its number', function () {
        $certificate = Certificate::factory()->for(Supplier::factory())->create([
            'certificate_number' => 'DE-ÖKO-001.276-0059778.2025.002',
        ]);

        KisServer::tool(RequestUploadUrlTool::class, [
            'target_type' => 'certificate',
            'target' => 'de-öko-001.276-0059778.2025.002',
            'collection' => 'document',
        ])
            ->assertOk()
            ->assertSee('/api/uploads/certificate/'.$certificate->id.'/document');
    });

    it('rejects a collection that does not exist on the target', function () {
        $certificate = Certificate::factory()->for(Supplier::factory())->create();

        KisServer::tool(RequestUploadUrlTool::class, [
            'target_type' => 'certificate',
            'target' => (string) $certificate->id,
            'collection' => 'invoice',
        ])->assertSee('not available');
    });

    it('errors on an unknown record', function () {
        KisServer::tool(RequestUploadUrlTool::class, [
            'target_type' => 'delivery',
            'target' => '999999',
            'collection' => 'invoice',
        ])->assertSee('No delivery matching');
    });
});

describe('certificates', function () {
    it('links the control body by öko-code', function () {
        BioInspector::factory()->create(['label' => 'DE-ÖKO-006', 'company' => 'ABCERT AG']);
        $supplier = Supplier::factory()->create(['shortname' => 'Gamma Supply']);

        KisServer::tool(CreateCertificateTool::class, [
            'supplier' => 'Gamma Supply',
            'oeko_code' => 'DE-ÖKO-006',
            'certificate_number' => 'ABC-123',
            'valid_from' => '2025-01-01',
            'valid_until' => '2026-01-01',
            'activities' => ['Aufbereitung', 'Einfuhr'],
            'product_categories' => ['a', 'd'],
        ])->assertOk()->assertSee('ABC-123');

        $this->assertDatabaseHas('certificates', [
            'supplier_id' => $supplier->id,
            'certificate_number' => 'ABC-123',
        ]);
    });

    it('errors on an unknown öko-code', function () {
        Supplier::factory()->create(['shortname' => 'Gamma Supply']);

        KisServer::tool(CreateCertificateTool::class, [
            'supplier' => 'Gamma Supply',
            'oeko_code' => 'XX-ÖKO-999',
            'certificate_number' => 'ABC-123',
            'valid_from' => '2025-01-01',
            'valid_until' => '2026-01-01',
        ])->assertHasErrors();
    });

    it('rejects an invalid activity', function () {
        BioInspector::factory()->create(['label' => 'DE-ÖKO-006']);
        Supplier::factory()->create(['shortname' => 'Gamma Supply']);

        KisServer::tool(CreateCertificateTool::class, [
            'supplier' => 'Gamma Supply',
            'oeko_code' => 'DE-ÖKO-006',
            'certificate_number' => 'ABC-123',
            'valid_from' => '2025-01-01',
            'valid_until' => '2026-01-01',
            'activities' => ['Frobnicating'],
        ])->assertHasErrors();
    });
});

describe('deliveries', function () {
    it('creates containers and freezes the covering certificate', function () {
        $inspector = BioInspector::factory()->create(['label' => 'DE-ÖKO-001', 'company' => 'Kiwa']);
        $supplier = Supplier::factory()->create(['shortname' => 'Alpha Supply']);
        Certificate::factory()->for($supplier)->create([
            'bio_inspector_id' => $inspector->id,
            'certificate_number' => 'CERT-2025',
            'valid_from' => '2025-01-01',
            'valid_until' => '2027-01-01',
            'issued_at' => '2025-01-01',
        ]);
        Item::factory()->create(['name' => 'Material A', 'default_supplier_id' => $supplier->id]);

        KisServer::tool(CreateDeliveryTool::class, [
            'supplier' => 'Alpha Supply',
            'delivered_date' => '2026-05-01',
            'containers' => [
                ['item' => 'Material A', 'charge' => 'CH-100', 'size_grams' => 5000, 'bio' => true],
            ],
        ])->assertOk()->assertSee('CERT-2025')->assertSee('CH-100');

        $delivery = Delivery::latest('id')->first();

        expect($delivery)->not->toBeNull()
            ->and($delivery->frozenOekoCode())->toBe('DE-ÖKO-001');

        $this->assertDatabaseHas('stock_containers', ['delivery_id' => $delivery->id, 'charge' => 'CH-100']);
    });

    it('warns when no certificate covers the delivery date', function () {
        $supplier = Supplier::factory()->create(['shortname' => 'Alpha Supply']);
        Item::factory()->create(['name' => 'Material A', 'default_supplier_id' => $supplier->id]);

        KisServer::tool(CreateDeliveryTool::class, [
            'supplier' => 'Alpha Supply',
            'delivered_date' => '2026-05-01',
            'containers' => [
                ['item' => 'Material A', 'charge' => 'CH-200', 'size_grams' => 3000],
            ],
        ])->assertOk()->assertSee('Kein gültiges Zertifikat');

        $delivery = Delivery::latest('id')->first();

        expect($delivery->frozenOekoCode())->toBeNull();

        $this->assertDatabaseHas('stock_containers', ['delivery_id' => $delivery->id, 'charge' => 'CH-200']);
    });

    it('fails before writing anything when a material is unknown', function () {
        Supplier::factory()->create(['shortname' => 'Alpha Supply']);

        KisServer::tool(CreateDeliveryTool::class, [
            'supplier' => 'Alpha Supply',
            'delivered_date' => '2026-05-01',
            'containers' => [
                ['item' => 'Unknown Material', 'charge' => 'CH-300', 'size_grams' => 1000],
            ],
        ])->assertHasErrors();

        $this->assertDatabaseCount('deliveries', 0);
        $this->assertDatabaseMissing('stock_containers', ['charge' => 'CH-300']);
    });

    it('shows the containers and the frozen certificate', function () {
        $inspector = BioInspector::factory()->create(['label' => 'DE-ÖKO-001']);
        $supplier = Supplier::factory()->create(['shortname' => 'Alpha Supply']);
        Certificate::factory()->for($supplier)->create([
            'bio_inspector_id' => $inspector->id,
            'certificate_number' => 'CERT-XYZ',
            'valid_from' => '2025-01-01',
            'valid_until' => '2027-01-01',
            'issued_at' => '2025-01-01',
        ]);
        $material = Item::factory()->create(['name' => 'Material A', 'default_supplier_id' => $supplier->id]);
        $delivery = receivedOn('2026-05-01', [[$material, 'CH-999', 4000]], $supplier)->first()->delivery;

        KisServer::tool(GetDeliveryTool::class, ['delivery_id' => $delivery->id])
            ->assertOk()
            ->assertSee('CH-999')
            ->assertSee('CERT-XYZ');
    });
});

describe('products', function () {
    it('creates a product with a recipe', function () {
        $type = ProductType::create(['name' => 'Single', 'compound' => false]);
        Item::factory()->create(['name' => 'Material A']);

        KisServer::tool(CreateProductTool::class, [
            'name' => 'Product A',
            'type' => 'Single',
            'recipe' => [
                ['item' => 'Material A', 'percentage' => 100],
            ],
        ])->assertOk()->assertSee('Product A');

        $product = Product::where('name', 'Product A')->first();

        expect($product)->not->toBeNull()
            ->and($product->product_type_id)->toBe($type->id)
            ->and($product->recipeMaterials()->pluck('name')->all())->toBe(['Material A']);
    });

    it('rejects a recipe that does not sum to 100 without creating the product', function () {
        ProductType::create(['name' => 'Blend', 'compound' => true]);
        Item::factory()->create(['name' => 'Material A']);
        Item::factory()->create(['name' => 'Material B']);

        KisServer::tool(CreateProductTool::class, [
            'name' => 'Half Blend',
            'type' => 'Blend',
            'recipe' => [
                ['item' => 'Material A', 'percentage' => 30],
                ['item' => 'Material B', 'percentage' => 40],
            ],
        ])->assertHasErrors(['Product not created: Recipe shares must sum to 100 %, got 70.000 %.']);

        expect(Product::where('name', 'Half Blend')->exists())->toBeFalse();
    });
});

describe('containers', function () {
    it('lists open containers only by default', function () {
        $material = Item::factory()->create(['name' => 'Material C']);
        openContainer($material, 'AKTIV1');
        app(CloseEmptyContainer::class)->execute(openContainer($material, 'WEG1'));

        KisServer::tool(FindContainersByItemTool::class, ['item' => 'Material C'])
            ->assertOk()
            ->assertSee('AKTIV1')
            ->assertDontSee('WEG1');
    });

    it('includes closed containers when asked', function () {
        $material = Item::factory()->create(['name' => 'Material D']);
        openContainer($material, 'AKTIV2');
        app(CloseEmptyContainer::class)->execute(openContainer($material, 'WEG2'));

        KisServer::tool(FindContainersByItemTool::class, [
            'item' => 'Material D',
            'include_closed' => true,
        ])
            ->assertOk()
            ->assertSee('AKTIV2')
            ->assertSee('WEG2')
            ->assertSee('ENTSORGT');
    });

    it('errors when the material is unknown', function () {
        KisServer::tool(FindContainersByItemTool::class, ['item' => 'Gibtsnicht'])
            ->assertHasErrors();
    });

    it('finds containers by lot number', function () {
        openContainer(Item::factory()->create(['name' => 'Material E']), 'LOT-77', 1500);

        KisServer::tool(FindContainerByLotTool::class, ['charge' => 'LOT-7'])
            ->assertOk()
            ->assertSee('Material E')
            ->assertSee('1.50 kg/1.50 kg');
    });

    it('closes multiple containers by id', function () {
        $material = Item::factory()->create(['name' => 'Material F']);
        $a = openContainer($material, 'F-1');
        $b = openContainer($material, 'F-2');

        KisServer::tool(CloseContainersTool::class, ['container_ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertSee('Entsorgt (2)');

        expect($a->fresh()->isOpen())->toBeFalse()
            ->and($b->fresh()->isOpen())->toBeFalse()
            ->and(containerOnHand($a))->toBe('0.000');
    });

    it('skips containers that are unknown or already closed', function () {
        $material = Item::factory()->create(['name' => 'Material G']);
        $active = openContainer($material, 'G-1');
        $already = openContainer($material, 'G-2');
        app(CloseEmptyContainer::class)->execute($already);

        KisServer::tool(CloseContainersTool::class, [
            'container_ids' => [$active->id, $already->id, 999999],
        ])
            ->assertOk()
            ->assertSee('Entsorgt (1)')
            ->assertSee('Übersprungen (2)')
            ->assertSee('bereits Entsorgt')
            ->assertSee('nicht gefunden');

        expect($active->fresh()->isOpen())->toBeFalse();
    });

    it('errors when nothing could be closed', function () {
        KisServer::tool(CloseContainersTool::class, ['container_ids' => [999999]])
            ->assertHasErrors();
    });
});

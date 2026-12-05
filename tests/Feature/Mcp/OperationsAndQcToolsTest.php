<?php

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Stock\Actions\ReceivePooledStock;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Support\PooledStock;
use App\Domain\Stock\Support\Thousandths;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\AdjustContainerStockTool;
use App\Mcp\Tools\AdjustPackagingStockTool;
use App\Mcp\Tools\ApproveDeliveryInspectionTool;
use App\Mcp\Tools\BlockLotTool;
use App\Mcp\Tools\CreateItemTool;
use App\Mcp\Tools\GetMassBalanceTool;
use App\Mcp\Tools\GetOperationalStatusTool;
use App\Mcp\Tools\ListStockMovementsTool;
use App\Mcp\Tools\ReceivePackagingStockTool;
use App\Mcp\Tools\RecordStockLossTool;
use App\Mcp\Tools\ReleaseLotTool;
use Carbon\CarbonImmutable;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-05 09:00:00');

    $this->operator = operatorUser();
    $this->material = materialNamed('Material A');
    [$this->first, $this->second] = receivedOn('2026-11-02', [
        [$this->material, 'A-1', 1000],
        [$this->material, 'A-2', 1000],
    ])->all();
});

afterEach(function () {
    expectLedgerReconciles();
});

function mcpDocuments(): int
{
    return StockDocument::query()->where('actor_source', ActorSource::Mcp->value)->count();
}

describe('get-operational-status', function () {
    it('reports a calm day', function () {
        KisServer::actingAs($this->operator)->tool(GetOperationalStatusTool::class, [])
            ->assertOk()
            ->assertSee('Alles im grünen Bereich')
            ->assertSee('Offene Abfüllungen (0): keine');
    });

    it('reports quarantine, expiry and urgent reorders', function () {
        $held = receivedOn('2026-11-03', [[$this->material, 'Q-1', 500]], inspection: ['approved' => false])->first();
        $this->first->update(['bestbefore' => '2026-11-30']);
        productVariant('Product A', [$this->material->id => 100], size: 1000, stock: -3);

        KisServer::actingAs($this->operator)->tool(GetOperationalStatusTool::class, [])
            ->assertOk()
            ->assertSee('Handlungsbedarf')
            ->assertSee("Lieferungen #{$held->delivery_id}")
            ->assertSee('MHD: 1 abgelaufen')
            ->assertSee('Material A: Bestand 2.500 g, reserviert 3.000 g, fehlen 500 g');
    });
});

describe('list-stock-movements', function () {
    it('lists movements filtered by item, charge, type and date', function () {
        KisServer::actingAs($this->operator)->tool(RecordStockLossTool::class, ['container_id' => $this->first->id, 'grams' => 25, 'reason' => 'spillage']);

        KisServer::tool(ListStockMovementsTool::class, ['item' => 'Material A'])
            ->assertOk()
            ->assertSee('Buchungen (3)')
            ->assertSee('Verlust (Verschüttet)')
            ->assertSee('−25 g')
            ->assertSee('Operator (MCP)');

        KisServer::tool(ListStockMovementsTool::class, ['charge' => 'A-2'])
            ->assertSee('Buchungen (1)')
            ->assertSee('Charge A-2');

        KisServer::tool(ListStockMovementsTool::class, ['type' => 'loss', 'limit' => 1])
            ->assertSee('Buchungen (1, auf 1 begrenzt)');

        KisServer::tool(ListStockMovementsTool::class, ['from' => '2026-12-06'])
            ->assertSee('Keine Buchungen');
    });

    it('rejects an unknown type and item', function () {
        KisServer::tool(ListStockMovementsTool::class, ['type' => 'gift'])->assertHasErrors(['type must be one of']);
        KisServer::tool(ListStockMovementsTool::class, ['item' => 'Unbekannt'])->assertHasErrors(['Kein Artikel']);
    });
});

describe('get-mass-balance', function () {
    it('reports the raw-material balance with anomalies', function () {
        KisServer::actingAs($this->operator)->tool(AdjustContainerStockTool::class, ['adjustments' => [['container_id' => $this->first->id, 'counted_grams' => 1100]]]);

        KisServer::tool(GetMassBalanceTool::class, ['from' => '2026-11-01', 'to' => '2026-12-31'])
            ->assertOk()
            ->assertSee('1 Rohstoffe, 1 auffällig')
            ->assertSee('Material A: Anfang 0.00 kg + Eingang 2.00 kg')
            ->assertSee('Mehrmenge durch Korrektur');

        KisServer::tool(GetMassBalanceTool::class, ['only_issues' => true, 'item' => 'Unbekannt'])->assertHasErrors(['Kein Rohstoff']);
    });
});

describe('approve-delivery-inspection', function () {
    it('releases quarantined containers into the warehouse', function () {
        $held = receivedOn('2026-11-03', [[$this->material, 'Q-1', 500]], inspection: ['approved' => false])->first();

        KisServer::actingAs($this->operator)->tool(ApproveDeliveryInspectionTool::class, ['delivery_id' => $held->delivery_id])
            ->assertOk()
            ->assertSee("Lieferung #{$held->delivery_id} freigegeben")
            ->assertSee("Gebinde #{$held->id} Material A · Charge Q-1 · 500 g");

        expect($held->lot->fresh()->status)->toBe(LotStatus::Unrestricted)
            ->and(containerOnHand($held))->toBe('500.000')
            ->and(StockDocument::query()->where('type', StockDocumentType::Transfer->value)->value('actor_source'))->toBe(ActorSource::Mcp);
    });

    it('rejects an unknown delivery', function () {
        KisServer::tool(ApproveDeliveryInspectionTool::class, ['delivery_id' => 999])->assertHasErrors(['Keine Lieferung']);
    });
});

describe('adjust-container-stock', function () {
    it('books several counts in one call and closes a container counted at zero', function () {
        KisServer::actingAs($this->operator)->tool(AdjustContainerStockTool::class, [
            'adjustments' => [
                ['container_id' => $this->first->id, 'counted_grams' => 950],
                ['charge' => 'A-2', 'item' => 'Material A', 'counted_grams' => 0],
            ],
        ])
            ->assertOk()
            ->assertSee('Inventur gebucht: 2 von 2 Gebinden angepasst, Differenz gesamt −1.050 g')
            ->assertSee('1.000 g → 950 g (−50 g)')
            ->assertSee('— geschlossen');

        $adjustment = StockDocument::query()->where('type', StockDocumentType::Adjustment->value)->sole();

        expect(containerOnHand($this->first))->toBe('950.000')
            ->and($this->second->fresh()->status)->toBe(ContainerStatus::Closed)
            ->and($adjustment->reason)->toBe(StockMovementReason::Stocktake)
            ->and($adjustment->actor_source)->toBe(ActorSource::Mcp)
            ->and($adjustment->actor_id)->toBe($this->operator->id)
            ->and($adjustment->note)->toBe('Inventur 05.12.2026');
    });

    it('leaves matching counts alone', function () {
        KisServer::actingAs($this->operator)->tool(AdjustContainerStockTool::class, [
            'adjustments' => [['container_id' => $this->first->id, 'counted_grams' => 1000]],
        ])->assertSee('0 von 1 Gebinden angepasst')->assertSee('unverändert');

        expect(mcpDocuments())->toBe(0);
    });

    it('books nothing when one container cannot be resolved', function () {
        KisServer::actingAs($this->operator)->tool(AdjustContainerStockTool::class, [
            'adjustments' => [
                ['container_id' => $this->first->id, 'counted_grams' => 900],
                ['charge' => 'nope', 'counted_grams' => 10],
            ],
        ])->assertHasErrors(['Nichts wurde gebucht']);

        expect(mcpDocuments())->toBe(0)
            ->and(containerOnHand($this->first))->toBe('1000.000');
    });

    it('refuses the same container twice and an unknown reason', function () {
        KisServer::tool(AdjustContainerStockTool::class, ['adjustments' => [
            ['container_id' => $this->first->id, 'counted_grams' => 900],
            ['charge' => 'A-1', 'counted_grams' => 800],
        ]])->assertHasErrors(['mehrfach angegeben']);

        KisServer::tool(AdjustContainerStockTool::class, [
            'adjustments' => [['container_id' => $this->first->id, 'counted_grams' => 900]],
            'reason' => 'reversal',
        ])->assertHasErrors(['reason must be one of']);
    });
});

describe('record-stock-loss', function () {
    it('books a partial loss by charge', function () {
        KisServer::actingAs($this->operator)->tool(RecordStockLossTool::class, ['charge' => 'A-1', 'grams' => 12.5, 'reason' => 'sample', 'note' => 'Rückstellmuster'])
            ->assertOk()
            ->assertSee('12,5 g Probe / Muster')
            ->assertSee('Verbleibend: 987,5 g');

        expect(containerOnHand($this->first))->toBe('987.500')
            ->and($this->first->fresh()->isOpen())->toBeTrue();
    });

    it('refuses more than is left and a reason that is not a loss', function () {
        KisServer::tool(RecordStockLossTool::class, ['container_id' => $this->first->id, 'grams' => 5000, 'reason' => 'spillage'])->assertHasErrors(['Insufficient stock']);
        KisServer::tool(RecordStockLossTool::class, ['container_id' => $this->first->id, 'grams' => 5, 'reason' => 'stocktake'])->assertHasErrors(['reason must be one of']);
    });
});

describe('block-lot and release-lot', function () {
    it('blocks a lot into quarantine and releases it back', function () {
        KisServer::actingAs($this->operator)->tool(BlockLotTool::class, ['charge' => 'A-1', 'note' => 'Fremdkörper gefunden'])
            ->assertOk()
            ->assertSee('Charge A-1 (Material A) gesperrt, 1 Gebinde in die Quarantäne umgebucht');

        expect($this->first->lot->fresh()->status)->toBe(LotStatus::Blocked)
            ->and(containerOnHand($this->first, LocationCode::Quarantine))->toBe('1000.000');

        KisServer::actingAs($this->operator)->tool(ReleaseLotTool::class, ['lot_id' => $this->first->lot_id, 'note' => 'Nachprüfung ok'])
            ->assertOk()
            ->assertSee('Charge A-1 (Material A) freigegeben, 1 Gebinde ins Lager umgebucht');

        expect($this->first->lot->fresh()->status)->toBe(LotStatus::Unrestricted)
            ->and($this->first->lot->fresh()->notes)->toContain('Nachprüfung ok')
            ->and(containerOnHand($this->first))->toBe('1000.000')
            ->and(mcpDocuments())->toBe(2);
    });

    it('requires a note and an unambiguous lot', function () {
        stockedContainer(materialNamed('Material B'), 'A-1', 100);

        KisServer::tool(BlockLotTool::class, ['charge' => 'A-1'])->assertHasErrors(['Say why']);
        KisServer::tool(BlockLotTool::class, ['charge' => 'A-1', 'note' => 'x'])->assertHasErrors(['mehrdeutig']);
        KisServer::tool(ReleaseLotTool::class, ['charge' => 'A-1', 'item' => 'Material B', 'note' => 'ok'])->assertOk();
        KisServer::tool(ReleaseLotTool::class, ['lot_id' => 999, 'note' => 'ok'])->assertHasErrors(['Keine Charge']);
    });

    it('releases a lot that was blocked in the ui', function () {
        app(BlockLot::class)->execute($this->second->lot, 'Geruch');

        KisServer::tool(ReleaseLotTool::class, ['charge' => 'A-2', 'note' => 'Geruch verflogen'])->assertOk();

        expect(containerOnHand($this->second))->toBe('1000.000');
    });
});

describe('packaging', function () {
    it('creates a packaging item counted in pieces', function () {
        KisServer::tool(CreateItemTool::class, ['name' => 'Pouch S', 'type' => 'packaging'])
            ->assertOk()
            ->assertSee('Created packaging item')
            ->assertSee('Einheit: Stk.');

        $pouch = Item::query()->where('name', 'Pouch S')->sole();

        expect($pouch->type)->toBe(ItemType::Packaging)
            ->and($pouch->base_unit)->toBe(UnitOfMeasure::Piece)
            ->and($pouch->is_lot_tracked)->toBeFalse()
            ->and($pouch->is_container_tracked)->toBeFalse();
    });

    it('still creates raw materials by default', function () {
        KisServer::tool(CreateItemTool::class, ['name' => 'Material Z'])->assertOk()->assertSee('Created material');

        expect(Item::query()->where('name', 'Material Z')->value('type'))->toBe(ItemType::RawMaterial);
    });

    it('receives and counts packaging', function () {
        $pouch = Item::createPackaging('Pouch S');
        $label = Item::createPackaging('Label S');
        app(ReceivePooledStock::class)->execute($label, 40);

        KisServer::actingAs($this->operator)->tool(ReceivePackagingStockTool::class, ['item' => 'pouch', 'quantity' => 500, 'note' => 'LS-123'])
            ->assertOk()
            ->assertSee('500 Stk. Pouch S')
            ->assertSee('Bestand jetzt 500 Stk.');

        KisServer::actingAs($this->operator)->tool(AdjustPackagingStockTool::class, ['counts' => [
            ['item' => 'Pouch S', 'counted' => 488],
            ['item' => $label->id, 'counted' => 40],
        ]])
            ->assertOk()
            ->assertSee('Pouch S: 500 Stk. → 488 Stk. (−12 Stk.)')
            ->assertSee('Label S: 40 Stk. → 40 Stk. (±0 Stk.) · unverändert');

        expect(PooledStock::onHand($pouch) / Thousandths::SCALE)->toEqual(488)
            ->and(mcpDocuments())->toBe(2);
    });

    it('refuses raw materials and books nothing on a bad count', function () {
        $pouch = Item::createPackaging('Pouch S');
        app(ReceivePooledStock::class)->execute($pouch, 100);

        KisServer::tool(ReceivePackagingStockTool::class, ['item' => 'Material A', 'quantity' => 5])->assertHasErrors(['Kein Verpackungsartikel']);
        KisServer::tool(AdjustPackagingStockTool::class, ['counts' => [
            ['item' => 'Pouch S', 'counted' => 90],
            ['item' => 'Unbekannt', 'counted' => 1],
        ]])->assertHasErrors(['Nichts wurde gebucht']);

        expect(PooledStock::onHand($pouch) / Thousandths::SCALE)->toEqual(100);
    });
});

<?php

use App\Filament\Pages\Warenweg;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\TraceChargeTool;
use App\Models\BioInspector;
use App\Models\Certificate;
use App\Models\Delivery;
use App\Models\Supplier;
use Livewire\Livewire;

/**
 * A certified and an uncertified supplier feeding a blend and a single-material product:
 *
 *   2026-01-10  Alpha Supply delivery 1 (certified, released): Material A container A, charge K-100, 1000 g
 *   2026-02-01  Uncertified Supply delivery (no certificate, released then withdrawn): Material B container M, charge M-200, 1000 g
 *   2026-02-10  Blend A (50/50) 4 × 100 g from containers A + M     → generated lot number
 *   2026-03-15  Alpha Supply delivery 2 (certified, released): Material A container B, charge K-100, 500 g
 *   2026-04-01  Product A 2 × 100 g from container B               → lot number K-100 passed through
 */
beforeEach(function () {
    $this->actingAs(operatorUser());

    $this->alpha = Supplier::factory()->create(['shortname' => 'Alpha Supply', 'company' => 'Alpha Supply GmbH']);
    $this->uncertified = Supplier::factory()->create(['shortname' => 'Uncertified Supply', 'company' => 'Uncertified Supply KG']);

    Certificate::factory()->for($this->alpha)->create([
        'bio_inspector_id' => BioInspector::factory()->create(['label' => 'DE-ÖKO-039'])->id,
        'certificate_number' => 'CERT-2026-A',
        'valid_from' => '2025-01-01',
        'valid_until' => '2027-12-31',
        'issued_at' => '2025-01-01',
    ]);

    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');

    $this->containerA = receivedOn('2026-01-10', [[$this->materialA, 'K-100', 1000]], $this->alpha, fullyPassedInspection())->first();
    $this->containerM = receivedOn('2026-02-01', [[$this->materialB, 'M-200', 1000]], $this->uncertified)->first();
    $this->containerB = receivedOn('2026-03-15', [[$this->materialA, 'K-100', 500]], $this->alpha, fullyPassedInspection())->first();

    $this->january = $this->containerA->delivery;
    $this->february = $this->containerM->delivery;
    $this->march = $this->containerB->delivery;

    // The uncertified delivery's release was withdrawn after its goods were used.
    $this->february->update(['bio_inspection' => ['approved' => false]]);

    $blend = publishedProduct('Blend A', [$this->materialA->id => 50, $this->materialB->id => 50]);
    $this->blend = $blend->variants->first();
    $this->blendBatch = postedBatch('2026-02-10', $blend, [$this->blend->id => 4], [$this->containerA->id => 200, $this->containerM->id => 200]);

    $single = publishedProduct('Product A', [$this->materialA->id => 100]);
    $this->single = $single->variants->first();
    $this->singleBatch = postedBatch('2026-04-01', $single, [$this->single->id => 2], [$this->containerB->id => 200]);
});

/**
 * @return array<string, bool>
 */
function fullyPassedInspection(): array
{
    return [
        'approved' => true,
        'certificateValid' => true,
        'goodsMatchValidity' => true,
        'hasInvoice' => true,
        'codeOnInvoice' => true,
        'hasDeliveryNote' => true,
        'codeOnDeliveryNote' => true,
        'codeOnBag' => true,
    ];
}

function traceWarenweg(string $type, int|string $subject, ?string $from = null, ?string $to = null): Warenweg
{
    $query = $type === 'charge'
        ? ['type' => $type, 'charge' => $subject]
        : ['type' => $type, 'entityId' => $subject];

    return Livewire::withQueryParams(array_filter([...$query, 'dateFrom' => $from, 'dateTo' => $to]))
        ->test(Warenweg::class)
        ->assertOk()
        ->instance();
}

/**
 * @return list<string>
 */
function warenwegNodeIds(Warenweg $page): array
{
    return collect($page->buildGraph()['nodes'])->pluck('data.id')->sort()->values()->all();
}

/**
 * @return list<string>
 */
function warenwegEdgeIds(Warenweg $page): array
{
    return collect($page->buildGraph()['edges'])->pluck('data.id')->sort()->values()->all();
}

/**
 * @return array<string, mixed>|null
 */
function warenwegNode(Warenweg $page, string $id): ?array
{
    return collect($page->buildGraph()['nodes'])->firstWhere('data.id', $id)['data'] ?? null;
}

/**
 * @param  list<string>  $ids
 * @return list<string>
 */
function sortedIds(array $ids): array
{
    sort($ids);

    return $ids;
}

describe('lot numbers', function () {
    it('passes a single-lot number through and generates one for a blend', function () {
        expect($this->singleBatch->printed_lot_number)->toBe('K-100')
            ->and($this->blendBatch->is_generated_lot_number)->toBeTrue()
            ->and($this->blendBatch->printed_lot_number)->not->toBe('K-100');
    });
});

describe('charge anchor', function () {
    it('collects every container and batch sharing the charge across deliveries', function () {
        $page = traceWarenweg('charge', 'K-100');

        expect($page->buildGraph()['anchor'])->toBe("container:{$this->containerA->id}")
            ->and(warenwegNodeIds($page))->toBe(sortedIds([
                "batch:{$this->blendBatch->id}",
                "batch:{$this->singleBatch->id}",
                "container:{$this->containerA->id}",
                "container:{$this->containerB->id}",
                "delivery:{$this->january->id}",
                "delivery:{$this->march->id}",
                "supplier:{$this->alpha->id}",
            ]))
            ->and(warenwegNode($page, "container:{$this->containerA->id}")['matched'])->toBeTrue();
    });

    it('leaves the other blend container out of a container charge trace', function () {
        expect(warenwegNodeIds(traceWarenweg('charge', 'K-100')))
            ->not->toContain("container:{$this->containerM->id}");
    });

    it('summarises the shown nodes', function () {
        expect(traceWarenweg('charge', 'K-100')->getAggregates())->toMatchArray([
            'suppliers' => 1,
            'deliveries' => 2,
            'containers' => 2,
            'batches' => 2,
            'unitsOut' => 6,
            'materials' => ['Material A'],
        ]);
    });

    it('anchors a blend charge on its batch with the full recipe behind it', function () {
        $page = traceWarenweg('charge', $this->blendBatch->printed_lot_number);

        expect($page->buildGraph()['anchor'])->toBe("batch:{$this->blendBatch->id}")
            ->and(warenwegNodeIds($page))->toBe(sortedIds([
                "batch:{$this->blendBatch->id}",
                "container:{$this->containerA->id}",
                "container:{$this->containerM->id}",
                "delivery:{$this->february->id}",
                "delivery:{$this->january->id}",
                "supplier:{$this->alpha->id}",
                "supplier:{$this->uncertified->id}",
            ]));
    });

    it('ignores the date window', function () {
        expect(warenwegNodeIds(traceWarenweg('charge', 'K-100', '2027-01-01', '2027-12-31')))
            ->toBe(warenwegNodeIds(traceWarenweg('charge', 'K-100')));
    });

    it('returns an empty graph for an unknown charge', function () {
        $page = traceWarenweg('charge', 'UNBEKANNT');

        expect($page->buildGraph())->toBe(['nodes' => [], 'edges' => [], 'anchor' => null])
            ->and($page->hasResult())->toBeFalse();
    });
});

describe('container anchor', function () {
    it('shows the origin and the batches the container fed', function () {
        expect(warenwegEdgeIds(traceWarenweg('container', $this->containerA->id)))->toBe(sortedIds([
            "container:{$this->containerA->id}__batch:{$this->blendBatch->id}",
            "delivery:{$this->january->id}__container:{$this->containerA->id}",
            "supplier:{$this->alpha->id}__delivery:{$this->january->id}",
        ]));
    });

    it('still opens links using the earlier anchor names', function () {
        $page = traceWarenweg('bag', $this->containerA->id);

        expect($page->type)->toBe('container')
            ->and($page->buildGraph()['anchor'])->toBe("container:{$this->containerA->id}");
    });
});

describe('batch anchor', function () {
    it('fans in to the containers drawn and out to the variants produced', function () {
        $page = traceWarenweg('batch', $this->blendBatch->id);

        expect(warenwegEdgeIds($page))->toBe(sortedIds([
            "batch:{$this->blendBatch->id}__variant:{$this->blend->id}",
            "container:{$this->containerA->id}__batch:{$this->blendBatch->id}",
            "container:{$this->containerM->id}__batch:{$this->blendBatch->id}",
            "delivery:{$this->february->id}__container:{$this->containerM->id}",
            "delivery:{$this->january->id}__container:{$this->containerA->id}",
            "supplier:{$this->alpha->id}__delivery:{$this->january->id}",
            "supplier:{$this->uncertified->id}__delivery:{$this->february->id}",
        ]))->and(warenwegNode($page, "batch:{$this->blendBatch->id}"))->toMatchArray([
            'label' => 'Blend A (100g)',
            'sublabel' => "Charge {$this->blendBatch->printed_lot_number}",
            'count' => 4,
            'badge' => 'Mischung',
        ]);
    });
});

describe('run anchor', function () {
    it('shows every posted batch of the run', function () {
        $page = traceWarenweg('run', $this->blendBatch->bottle_id);

        expect(warenwegEdgeIds($page))->toContain("run:{$this->blendBatch->bottle_id}__batch:{$this->blendBatch->id}")
            ->and(warenwegNodeIds($page))->not->toContain("batch:{$this->singleBatch->id}");
    });
});

describe('delivery anchor', function () {
    it('groups the delivered containers under their material without following them into batches', function () {
        $page = traceWarenweg('delivery', $this->january->id);

        expect(warenwegNodeIds($page))->toBe(sortedIds([
            "container:{$this->containerA->id}",
            "delivery:{$this->january->id}",
            "item:{$this->materialA->id}",
            "supplier:{$this->alpha->id}",
        ]))->and(warenwegEdgeIds($page))->toBe(sortedIds([
            "delivery:{$this->january->id}__item:{$this->materialA->id}",
            "item:{$this->materialA->id}__container:{$this->containerA->id}",
            "supplier:{$this->alpha->id}__delivery:{$this->january->id}",
        ]))->and(warenwegNode($page, "item:{$this->materialA->id}")['sublabel'])->toBe('1 Gebinde');
    });
});

describe('supplier anchor', function () {
    it('shows the supplier’s deliveries and their containers in the window', function () {
        $ids = warenwegNodeIds(traceWarenweg('supplier', $this->alpha->id, '2026-03-01', '2026-03-31'));

        expect($ids)->toContain("delivery:{$this->march->id}", "container:{$this->containerB->id}")
            ->and($ids)->not->toContain("delivery:{$this->january->id}");
    });
});

describe('material anchor', function () {
    it('shows every container of the material and the products it went into', function () {
        $page = traceWarenweg('item', $this->materialA->id);

        expect(warenwegNodeIds($page))->toContain(
            "container:{$this->containerA->id}",
            "container:{$this->containerB->id}",
        )->and(warenwegEdgeIds($page))->toContain(
            "item:{$this->materialA->id}__product:{$this->blend->product_id}",
            "item:{$this->materialA->id}__product:{$this->single->product_id}",
            "container:{$this->containerA->id}__item:{$this->materialA->id}",
        );
    });

    it('narrows containers by delivery date and products by run date', function () {
        $ids = warenwegNodeIds(traceWarenweg('item', $this->materialA->id, '2026-03-01', '2026-12-31'));

        expect($ids)->toContain("container:{$this->containerB->id}", "product:{$this->single->product_id}")
            ->and($ids)->not->toContain("container:{$this->containerA->id}")
            ->and($ids)->not->toContain("product:{$this->blend->product_id}");
    });
});

describe('product anchor', function () {
    it('fans a blend in from both materials with the containers actually used', function () {
        $page = traceWarenweg('product', $this->blend->product_id);
        $product = "product:{$this->blend->product_id}";

        expect(warenwegEdgeIds($page))->toBe(sortedIds([
            "container:{$this->containerA->id}__item:{$this->materialA->id}",
            "container:{$this->containerM->id}__item:{$this->materialB->id}",
            "delivery:{$this->february->id}__container:{$this->containerM->id}",
            "delivery:{$this->january->id}__container:{$this->containerA->id}",
            "item:{$this->materialA->id}__{$product}",
            "item:{$this->materialB->id}__{$product}",
            "supplier:{$this->alpha->id}__delivery:{$this->january->id}",
            "supplier:{$this->uncertified->id}__delivery:{$this->february->id}",
        ]))->and($page->getAggregates()['materials'])->toBe(['Material A', 'Material B']);
    });
});

describe('variant anchor', function () {
    it('fans in like its product', function () {
        $page = traceWarenweg('variant', $this->blend->id);

        expect(warenwegNode($page, "variant:{$this->blend->id}"))->toMatchArray([
            'type' => 'variant',
            'label' => 'Blend A',
            'sublabel' => '100 g',
            'matched' => true,
        ])->and(warenwegNodeIds($page))->toContain(
            "container:{$this->containerA->id}",
            "container:{$this->containerM->id}",
        );
    });

    it('shows only the variant when nothing was produced in the window', function () {
        expect(warenwegNodeIds(traceWarenweg('variant', $this->blend->id, '2026-01-01', '2026-01-31')))
            ->toBe(["variant:{$this->blend->id}"]);
    });
});

describe('compliance flags', function () {
    it('passes the supplier of a delivery with a frozen certificate', function () {
        expect(warenwegNode(traceWarenweg('container', $this->containerA->id), "supplier:{$this->alpha->id}"))->toMatchArray([
            'badge' => 'DE-ÖKO-039',
            'gap' => false,
            'gapReasons' => [],
        ]);
    });

    it('flags a released delivery whose certificate PDF was not copied', function () {
        expect(warenwegNode(traceWarenweg('container', $this->containerA->id), "delivery:{$this->january->id}"))->toMatchArray([
            'sublabel' => 'freigegeben',
            'gap' => true,
            'gapReasons' => ['Zertifikat fehlt'],
        ]);
    });

    it('flags a supplier and delivery without a frozen certificate', function () {
        $page = traceWarenweg('container', $this->containerM->id);

        expect(warenwegNode($page, "supplier:{$this->uncertified->id}"))->toMatchArray([
            'badge' => null,
            'gap' => true,
            'gapReasons' => ['Lieferung ohne Kontrollstellen-Snapshot'],
        ])->and(warenwegNode($page, "delivery:{$this->february->id}"))->toMatchArray([
            'sublabel' => 'gesperrt',
            'gapReasons' => ['Lieferung nicht freigegeben', 'Zertifikat fehlt', 'Offene Punkte in der Eingangskontrolle'],
        ])->and(collect($page->buildGraph()['edges'])->firstWhere('data.target', "container:{$this->containerM->id}")['data']['gap'])
            ->toBeTrue();
    });

    it('flags a released delivery that still has failed inbound checks', function () {
        $this->january->update(['bio_inspection' => ['approved' => true]]);

        expect(warenwegNode(traceWarenweg('container', $this->containerA->id), "delivery:{$this->january->id}")['gapReasons'])
            ->toBe(['Zertifikat fehlt', 'Offene Punkte in der Eingangskontrolle']);
    });

    it('groups the gap reasons in the aggregates', function () {
        $aggregates = traceWarenweg('product', $this->blend->product_id)->getAggregates();

        expect($aggregates['flaggedNodes'])->toBe(3)
            ->and($aggregates['gapGroups'][0])->toBe(['reason' => 'Zertifikat fehlt', 'count' => 2])
            ->and(collect($aggregates['gapGroups'])->pluck('count', 'reason')->all())->toEqualCanonicalizing([
                'Zertifikat fehlt' => 2,
                'Lieferung ohne Kontrollstellen-Snapshot' => 1,
                'Lieferung nicht freigegeben' => 1,
                'Offene Punkte in der Eingangskontrolle' => 1,
            ]);
    });
});

describe('node detail', function () {
    it('describes a container with its ledger consumption', function () {
        $detail = traceWarenweg('container', $this->containerA->id)->nodeDetail("container:{$this->containerA->id}");

        expect($detail['title'])->toBe('Material A')
            ->and($detail['amount'])->toBe(['total' => 1000.0, 'trashed' => 0.0, 'used' => 200.0, 'free' => 800.0])
            ->and($detail['rows'][0])->toBe(['label' => 'Charge', 'value' => 'K-100', 'highlight' => true])
            ->and($detail['urlLabel'])->toBe('Zum Gebinde');
    });

    it('describes a delivery with its release state', function () {
        $page = traceWarenweg('container', $this->containerA->id);

        expect($page->nodeDetail("delivery:{$this->january->id}"))->toMatchArray([
            'title' => 'Lieferung vom 10.01.2026',
            'released' => true,
        ])->and($page->nodeDetail("delivery:{$this->february->id}")['released'])->toBeFalse();
    });

    it('describes a product with its recipe in force', function () {
        expect(traceWarenweg('product', $this->blend->product_id)->nodeDetail("product:{$this->blend->product_id}")['recipe'])
            ->toBe([
                ['material' => 'Material A', 'percentage' => 50.0],
                ['material' => 'Material B', 'percentage' => 50.0],
            ]);
    });

    it('describes a batch and a supplier', function () {
        $page = traceWarenweg('container', $this->containerA->id);

        expect($page->nodeDetail("batch:{$this->blendBatch->id}"))->toMatchArray([
            'title' => 'Blend A',
            'count' => 4,
        ])->and($page->nodeDetail("supplier:{$this->alpha->id}")['rows'])->toContain(
            ['label' => 'Kontrollstellen-Nr. (aktuell)', 'value' => 'DE-ÖKO-039', 'highlight' => true],
        );
    });

    it('returns null for unknown nodes', function () {
        $page = traceWarenweg('container', $this->containerA->id);

        expect($page->nodeDetail('container:999999'))->toBeNull()
            ->and($page->nodeDetail('nonsense'))->toBeNull();
    });
});

describe('re-anchoring', function () {
    it('re-anchors on a clicked node', function () {
        Livewire::withQueryParams(['type' => 'container', 'entityId' => $this->containerA->id])
            ->test(Warenweg::class)
            ->call('traceNode', 'batch', $this->blendBatch->id)
            ->assertSet('type', 'batch')
            ->assertSet('entityId', $this->blendBatch->id);
    });
});

describe('trace-charge tool', function () {
    it('reports the origin and downstream batches of a charge', function () {
        KisServer::tool(TraceChargeTool::class, ['charge' => 'K-100'])
            ->assertOk()
            ->assertSee("Gebinde #{$this->containerA->id}, Charge K-100")
            ->assertSee("Gebinde #{$this->containerB->id}, Charge K-100")
            ->assertSee('Alpha Supply GmbH (Alpha Supply)')
            ->assertSee('Kontrollstelle: DE-ÖKO-039 (Zertifikat CERT-2026-A)')
            ->assertSee('Blend A')
            ->assertSee("Ansatz Charge {$this->blendBatch->printed_lot_number} am 10.02.2026")
            ->assertSee("Ansatz #{$this->singleBatch->id}, Charge K-100")
            ->assertSee('Product A');
    });

    it('reports a container without a frozen certificate', function () {
        KisServer::tool(TraceChargeTool::class, ['charge' => 'M-200'])
            ->assertOk()
            ->assertSee('Kontrollstelle: kein Zertifikat (Zertifikat —)')
            ->assertSee('Lieferung ohne Kontrollstellen-Snapshot');
    });

    it('errors for an unknown charge', function () {
        KisServer::tool(TraceChargeTool::class, ['charge' => 'UNBEKANNT'])
            ->assertHasErrors(['No container or batch found with charge "UNBEKANNT".']);
    });
});

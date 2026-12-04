<?php

use App\Filament\Pages\Warenweg;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\TraceChargeTool;
use App\Models\BioInspector;
use App\Models\Certificate;
use App\Models\Delivery;
use App\Models\Supplier;
use App\Services\Traceability\CertificateSnapshotter;
use Livewire\Livewire;

/**
 * A certified and an uncertified supplier feeding a blend and a single-material product:
 *
 *   2026-01-10  Alpha Supply delivery 1 (certified, released): Material A bag A, charge K-100, 1000 g
 *   2026-02-01  Uncertified Supply delivery (no certificate, not released): Material B bag M, charge M-200, 1000 g
 *   2026-02-10  Blend A (50/50) 4 × 100 g from bags A + M     → filling charge 2602101
 *   2026-03-15  Alpha Supply delivery 2 (certified, released): Material A bag B, charge K-100, 500 g
 *   2026-04-01  Product A 2 × 100 g from bag B               → filling charge K-100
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

    $this->january = certifiedDelivery('2026-01-10', $this->alpha);
    $this->february = deliveryOn('2026-02-01', $this->uncertified);
    $this->march = certifiedDelivery('2026-03-15', $this->alpha);

    $this->bagA = containerOf($this->materialA, 1000, ['charge' => 'K-100', 'delivery_id' => $this->january->id]);
    $this->bagM = containerOf($this->materialB, 1000, ['charge' => 'M-200', 'delivery_id' => $this->february->id]);
    $this->bagB = containerOf($this->materialA, 500, ['charge' => 'K-100', 'delivery_id' => $this->march->id]);

    $this->blend = productVariant('Blend A', [$this->materialA->id => 50, $this->materialB->id => 50]);
    $this->blendFilling = bottleFrom($this->blend, 4, '2026-02-10', [$this->bagA, $this->bagM]);

    $this->single = productVariant('Product A', [$this->materialA->id => 100]);
    $this->singleFilling = bottleFrom($this->single, 2, '2026-04-01', [$this->bagB]);
});

/**
 * A delivery with the supplier's certificate frozen onto it and a released,
 * fully passed goods-inbound inspection.
 */
function certifiedDelivery(string $date, Supplier $supplier): Delivery
{
    $delivery = deliveryOn($date, $supplier);
    $delivery->update(['bio_inspection' => [
        'approved' => true,
        'certificateValid' => true,
        'goodsMatchValidity' => true,
        'hasInvoice' => true,
        'codeOnInvoice' => true,
        'hasDeliveryNote' => true,
        'codeOnDeliveryNote' => true,
        'codeOnBag' => true,
    ]]);
    app(CertificateSnapshotter::class)->snapshotFromSupplier($delivery);

    return $delivery->fresh();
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

describe('charge anchor', function () {
    it('collects every bag and filling sharing the charge across deliveries', function () {
        $page = traceWarenweg('charge', 'K-100');

        expect($page->buildGraph()['anchor'])->toBe("bag:{$this->bagA->id}")
            ->and(warenwegNodeIds($page))->toBe(sortedIds([
                "bag:{$this->bagA->id}",
                "bag:{$this->bagB->id}",
                "delivery:{$this->january->id}",
                "delivery:{$this->march->id}",
                "filling:{$this->blendFilling->id}",
                "filling:{$this->singleFilling->id}",
                "supplier:{$this->alpha->id}",
            ]))
            ->and(warenwegNode($page, "bag:{$this->bagA->id}")['matched'])->toBeTrue();
    });

    it('matches a single-herb filling that inherited the bag charge', function () {
        expect($this->singleFilling->charge)->toBe('K-100')
            ->and($this->blendFilling->charge)->toBe('2602101');
    });

    it('leaves the other blend bag out of a bag charge trace', function () {
        expect(warenwegNodeIds(traceWarenweg('charge', 'K-100')))
            ->not->toContain("bag:{$this->bagM->id}");
    });

    it('summarises the shown nodes', function () {
        expect(traceWarenweg('charge', 'K-100')->getAggregates())->toMatchArray([
            'suppliers' => 1,
            'deliveries' => 2,
            'bags' => 2,
            'fillings' => 2,
            'unitsOut' => 6,
            'herbs' => ['Material A'],
        ]);
    });

    it('anchors a blend charge on its filling with the full recipe behind it', function () {
        $page = traceWarenweg('charge', '2602101');

        expect($page->buildGraph()['anchor'])->toBe("filling:{$this->blendFilling->id}")
            ->and(warenwegNodeIds($page))->toBe(sortedIds([
                "bag:{$this->bagA->id}",
                "bag:{$this->bagM->id}",
                "delivery:{$this->february->id}",
                "delivery:{$this->january->id}",
                "filling:{$this->blendFilling->id}",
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

describe('bag anchor', function () {
    it('shows the origin and the fillings the bag fed', function () {
        $page = traceWarenweg('bag', $this->bagA->id);

        expect(warenwegEdgeIds($page))->toBe(sortedIds([
            "bag:{$this->bagA->id}__filling:{$this->blendFilling->id}",
            "delivery:{$this->january->id}__bag:{$this->bagA->id}",
            "supplier:{$this->alpha->id}__delivery:{$this->january->id}",
        ]));
    });
});

describe('filling anchor', function () {
    it('fans in to the bags of the recipe and their origin', function () {
        $page = traceWarenweg('filling', $this->blendFilling->id);

        expect(warenwegEdgeIds($page))->toBe(sortedIds([
            "bag:{$this->bagA->id}__filling:{$this->blendFilling->id}",
            "bag:{$this->bagM->id}__filling:{$this->blendFilling->id}",
            "delivery:{$this->february->id}__bag:{$this->bagM->id}",
            "delivery:{$this->january->id}__bag:{$this->bagA->id}",
            "supplier:{$this->alpha->id}__delivery:{$this->january->id}",
            "supplier:{$this->uncertified->id}__delivery:{$this->february->id}",
        ]))->and(warenwegNode($page, "filling:{$this->blendFilling->id}"))->toMatchArray([
            'label' => 'Blend A (100g)',
            'sublabel' => 'Charge 2602101',
            'count' => 4,
            'badge' => 'Mischung',
        ]);
    });
});

describe('delivery anchor', function () {
    it('groups the delivered bags under their herb without following them into fillings', function () {
        $page = traceWarenweg('delivery', $this->january->id);

        expect(warenwegNodeIds($page))->toBe(sortedIds([
            "bag:{$this->bagA->id}",
            "delivery:{$this->january->id}",
            "herb:{$this->materialA->id}",
            "supplier:{$this->alpha->id}",
        ]))->and(warenwegEdgeIds($page))->toBe(sortedIds([
            "delivery:{$this->january->id}__herb:{$this->materialA->id}",
            "herb:{$this->materialA->id}__bag:{$this->bagA->id}",
            "supplier:{$this->alpha->id}__delivery:{$this->january->id}",
        ]))->and(warenwegNode($page, "herb:{$this->materialA->id}")['sublabel'])->toBe('1 Gebinde');
    });
});

describe('herb anchor', function () {
    it('shows every bag of the herb and the products it went into', function () {
        $page = traceWarenweg('herb', $this->materialA->id);

        expect(warenwegNodeIds($page))->toContain(
            "bag:{$this->bagA->id}",
            "bag:{$this->bagB->id}",
        )->and(warenwegEdgeIds($page))->toContain(
            "herb:{$this->materialA->id}__product:{$this->blend->product_id}",
            "herb:{$this->materialA->id}__product:{$this->single->product_id}",
            "bag:{$this->bagA->id}__herb:{$this->materialA->id}",
        );
    });

    it('narrows bags by delivery date and products by bottling date', function () {
        $page = traceWarenweg('herb', $this->materialA->id, '2026-03-01', '2026-12-31');

        $ids = warenwegNodeIds($page);

        expect($ids)->toContain("bag:{$this->bagB->id}", "product:{$this->single->product_id}")
            ->and($ids)->not->toContain("bag:{$this->bagA->id}")
            ->and($ids)->not->toContain("product:{$this->blend->product_id}");
    });
});

describe('product anchor', function () {
    it('fans a blend in from both herbs with the bags actually used', function () {
        $page = traceWarenweg('product', $this->blend->product_id);
        $product = "product:{$this->blend->product_id}";

        expect(warenwegEdgeIds($page))->toBe(sortedIds([
            "bag:{$this->bagA->id}__herb:{$this->materialA->id}",
            "bag:{$this->bagM->id}__herb:{$this->materialB->id}",
            "delivery:{$this->february->id}__bag:{$this->bagM->id}",
            "delivery:{$this->january->id}__bag:{$this->bagA->id}",
            "herb:{$this->materialA->id}__{$product}",
            "herb:{$this->materialB->id}__{$product}",
            "supplier:{$this->alpha->id}__delivery:{$this->january->id}",
            "supplier:{$this->uncertified->id}__delivery:{$this->february->id}",
        ]))->and($page->getAggregates()['herbs'])->toBe(['Material A', 'Material B']);
    });
});

describe('variant anchor', function () {
    it('fans in like its product', function () {
        $page = traceWarenweg('variant', $this->blend->id);

        expect(warenwegNode($page, "variant:{$this->blend->id}"))->toMatchArray([
            'type' => 'product',
            'label' => 'Blend A',
            'sublabel' => '100 g',
            'matched' => true,
        ])->and(warenwegNodeIds($page))->toContain(
            "bag:{$this->bagA->id}",
            "bag:{$this->bagM->id}",
        );
    });

    it('shows only the variant when nothing was bottled in the window', function () {
        $page = traceWarenweg('variant', $this->blend->id, '2026-01-01', '2026-01-31');

        expect(warenwegNodeIds($page))->toBe(["variant:{$this->blend->id}"]);
    });
});

describe('compliance flags', function () {
    it('passes the supplier of a delivery with a frozen certificate', function () {
        expect(warenwegNode(traceWarenweg('bag', $this->bagA->id), "supplier:{$this->alpha->id}"))->toMatchArray([
            'badge' => 'DE-ÖKO-039',
            'gap' => false,
            'gapReasons' => [],
        ]);
    });

    it('flags a released delivery whose certificate PDF was not copied', function () {
        // The snapshot froze the control body, but the certificate had no PDF,
        // so the delivery node still reports the document as missing.
        expect(warenwegNode(traceWarenweg('bag', $this->bagA->id), "delivery:{$this->january->id}"))->toMatchArray([
            'sublabel' => 'freigegeben',
            'gap' => true,
            'gapReasons' => ['Zertifikat fehlt'],
        ]);
    });

    it('flags a supplier and delivery without a frozen certificate', function () {
        $page = traceWarenweg('bag', $this->bagM->id);

        expect(warenwegNode($page, "supplier:{$this->uncertified->id}"))->toMatchArray([
            'badge' => null,
            'gap' => true,
            'gapReasons' => ['Lieferung ohne Kontrollstellen-Snapshot'],
        ])->and(warenwegNode($page, "delivery:{$this->february->id}"))->toMatchArray([
            'sublabel' => 'gesperrt',
            'gapReasons' => ['Lieferung nicht freigegeben', 'Zertifikat fehlt', 'Offene Punkte in der Eingangskontrolle'],
        ])->and(collect($page->buildGraph()['edges'])->firstWhere('data.target', "bag:{$this->bagM->id}")['data']['gap'])
            ->toBeTrue();
    });

    it('flags a released delivery that still has failed inbound checks', function () {
        $this->january->update(['bio_inspection' => ['approved' => true]]);

        expect(warenwegNode(traceWarenweg('bag', $this->bagA->id), "delivery:{$this->january->id}")['gapReasons'])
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
    it('describes a bag with its consumption', function () {
        $detail = traceWarenweg('bag', $this->bagA->id)->nodeDetail("bag:{$this->bagA->id}");

        expect($detail['title'])->toBe('Material A')
            ->and($detail['amount'])->toBe(['total' => 1000.0, 'trashed' => 0.0, 'used' => 200.0, 'free' => 800.0])
            ->and($detail['rows'][0])->toBe(['label' => 'Charge', 'value' => 'K-100', 'highlight' => true]);
    });

    it('describes a delivery with its release state', function () {
        $page = traceWarenweg('bag', $this->bagA->id);

        expect($page->nodeDetail("delivery:{$this->january->id}"))->toMatchArray([
            'title' => 'Lieferung vom 10.01.2026',
            'released' => true,
        ])->and($page->nodeDetail("delivery:{$this->february->id}")['released'])->toBeFalse();
    });

    it('describes a product with its recipe', function () {
        expect(traceWarenweg('product', $this->blend->product_id)->nodeDetail("product:{$this->blend->product_id}")['recipe'])
            ->toBe([
                ['herb' => 'Material A', 'percentage' => 50.0],
                ['herb' => 'Material B', 'percentage' => 50.0],
            ]);
    });

    it('describes a filling and a supplier', function () {
        $page = traceWarenweg('bag', $this->bagA->id);

        expect($page->nodeDetail("filling:{$this->blendFilling->id}"))->toMatchArray([
            'title' => 'Blend A',
            'count' => 4,
        ])->and($page->nodeDetail("supplier:{$this->alpha->id}")['rows'])->toContain(
            ['label' => 'Kontrollstellen-Nr. (aktuell)', 'value' => 'DE-ÖKO-039', 'highlight' => true],
        );
    });

    it('returns null for unknown nodes', function () {
        $page = traceWarenweg('bag', $this->bagA->id);

        expect($page->nodeDetail('bag:999999'))->toBeNull()
            ->and($page->nodeDetail('nonsense'))->toBeNull();
    });
});

describe('trace-charge tool', function () {
    it('reports the origin and downstream bottlings of a charge', function () {
        KisServer::tool(TraceChargeTool::class, ['charge' => 'K-100'])
            ->assertOk()
            ->assertSee("Bag #{$this->bagA->id}, Charge K-100")
            ->assertSee("Bag #{$this->bagB->id}, Charge K-100")
            ->assertSee('Alpha Supply GmbH (Alpha Supply)')
            ->assertSee('Kontrollstelle: DE-ÖKO-039 (Zertifikat CERT-2026-A)')
            ->assertSee('Blend A')
            ->assertSee('Abfüllung Charge 2602101 am 10.02.2026')
            ->assertSee('Product A');
    });

    it('reports a bag without a frozen certificate', function () {
        KisServer::tool(TraceChargeTool::class, ['charge' => 'M-200'])
            ->assertOk()
            ->assertSee('Kontrollstelle: kein Zertifikat (Zertifikat —)');
    });

    it('errors for an unknown charge', function () {
        KisServer::tool(TraceChargeTool::class, ['charge' => 'UNBEKANNT'])
            ->assertHasErrors(['No bag found with charge "UNBEKANNT".']);
    });
});

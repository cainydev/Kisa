<?php

use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\ReverseProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Traceability\DTOs\TraceQuery;
use App\Domain\Traceability\Services\AuditDocumentPresenter;
use App\Domain\Traceability\Services\ComplianceEvaluator;
use App\Domain\Traceability\Services\TraceabilityGraphBuilder;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\TraceChargeTool;
use App\Models\BioInspector;
use App\Models\Certificate;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->supplier = Supplier::factory()->create(['shortname' => 'Alpha Supply', 'company' => 'Alpha Supply GmbH']);
    Certificate::factory()->for($this->supplier)->create([
        'bio_inspector_id' => BioInspector::factory()->create(['label' => 'DE-ÖKO-001'])->id,
        'certificate_number' => 'CERT-1',
        'valid_from' => '2026-01-01',
        'valid_until' => '2026-12-31',
        'issued_at' => '2026-01-01',
    ]);

    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');

    [$this->a1, $this->a2, $this->b1] = receivedOn('2026-02-01', [
        [$this->materialA, 'A-1', 1000, ['bestBefore' => CarbonImmutable::parse('2026-12-31')]],
        [$this->materialA, 'A-2', 1000, ['bestBefore' => CarbonImmutable::parse('2026-03-01')]],
        [$this->materialB, 'B-1', 1000, ['bestBefore' => CarbonImmutable::parse('2026-12-31')]],
    ], $this->supplier, ['approved' => true])->all();

    $this->blend = publishedProduct('Blend A', [$this->materialA->id => 50, $this->materialB->id => 50]);
    $this->single = publishedProduct('Product A', [$this->materialA->id => 100]);

    $this->graphs = app(TraceabilityGraphBuilder::class);
    $this->compliance = app(ComplianceEvaluator::class);
});

/**
 * @return array<string, mixed>
 */
function graphOf(string $type, int|string $subject, ?string $from = null, ?string $to = null): array
{
    return app(TraceabilityGraphBuilder::class)->build($type === 'charge'
        ? new TraceQuery($type, charge: (string) $subject, from: $from, to: $to)
        : new TraceQuery($type, entityId: (int) $subject, from: $from, to: $to));
}

/**
 * @param  array<string, mixed>  $graph
 * @return array<string, mixed>|null
 */
function nodeOf(array $graph, string $id): ?array
{
    return collect($graph['nodes'])->firstWhere('data.id', $id)['data'] ?? null;
}

describe('graph builder', function () {
    it('traces a multi-lot blend back to every lot and its supplier', function () {
        $batch = postedBatch('2026-02-10', $this->blend, [$this->blend->variants->first()->id => 4], [$this->a1->id => 100, $this->a2->id => 100, $this->b1->id => 200]);

        $ids = collect(graphOf('batch', $batch->id)['nodes'])->pluck('data.id');

        expect($batch->is_generated_lot_number)->toBeTrue()
            ->and($ids)->toContain("container:{$this->a1->id}", "container:{$this->a2->id}", "container:{$this->b1->id}", "supplier:{$this->supplier->id}")
            ->and($ids)->toContain("variant:{$this->blend->variants->first()->id}");
    });

    it('finds a single-lot batch by the supplier lot number it passed through', function () {
        $batch = postedBatch('2026-02-10', $this->single, [$this->single->variants->first()->id => 1], [$this->a1->id => 100]);

        $graph = graphOf('charge', 'a-1');

        expect($batch->printed_lot_number)->toBe('A-1')
            ->and($graph['anchor'])->toBe("container:{$this->a1->id}")
            ->and(collect($graph['edges'])->pluck('data.id'))->toContain("container:{$this->a1->id}__batch:{$batch->id}");
    });

    it('excludes a reversed batch from what a container fed', function () {
        $batch = postedBatch('2026-02-10', $this->single, [$this->single->variants->first()->id => 1], [$this->a1->id => 100]);
        app(ReverseProductionBatch::class)->execute($batch, allowSyncedOutputs: true);

        $graph = graphOf('container', $this->a1->id);

        expect(collect($graph['nodes'])->pluck('data.id'))->not->toContain("batch:{$batch->id}")
            ->and(graphOf('batch', $batch->id)['nodes'])->toBe([]);
    });

    it('ignores draft batches that drew nothing yet', function () {
        $draft = app(CreateProductionBatch::class)->execute(productionRun(), $this->single, [
            new BatchOutputInput($this->single->variants->first()->id, 1),
        ]);

        expect(collect(graphOf('item', $this->materialA->id)['nodes'])->pluck('data.id'))
            ->not->toContain("product:{$this->single->id}")
            ->and(graphOf('batch', $draft->id)['nodes'])->toBe([]);
    });
});

describe('compliance evaluator', function () {
    it('accepts a frozen certificate valid on the delivery date', function () {
        expect($this->compliance->certificate($this->a1->delivery))->toBe([]);
    });

    it('flags a delivery without a certificate snapshot', function () {
        $other = receivedOn('2026-02-01', [[$this->materialA, 'X-1', 100]])->first();

        expect($this->compliance->certificate($other->delivery))->toBe([ComplianceEvaluator::NO_SNAPSHOT]);
    });

    it('flags a certificate that does not cover the delivery date', function () {
        $late = receivedOn('2027-03-01', [[$this->materialA, 'L-1', 100]], $this->supplier)->first()->delivery;
        $late->update(['certificate_snapshot' => [...($this->a1->delivery->certificate_snapshot), 'valid_until' => '2026-12-31']]);

        expect($this->compliance->certificate($late->fresh()))->toBe([ComplianceEvaluator::CERTIFICATE_NOT_VALID]);
    });

    it('flags an unapproved inbound inspection', function () {
        $delivery = receivedOn('2026-02-01', [[$this->materialA, 'Q-1', 100]], $this->supplier, ['approved' => false])->first()->delivery;

        expect($this->compliance->delivery($delivery))->toContain(ComplianceEvaluator::NOT_RELEASED)
            ->and($this->compliance->deliveryPasses($delivery))->toBeFalse();
    });

    it('flags a blocked lot and a lot still in inspection', function () {
        app(BlockLot::class)->execute($this->a1->lot, 'Laborbefund');
        $quarantined = receivedOn('2026-02-01', [[$this->materialA, 'Q-2', 100]], inspection: ['approved' => false])->first();

        expect($this->compliance->container($this->a1->fresh('lot')))->toContain(ComplianceEvaluator::LOT_BLOCKED)
            ->and($this->compliance->container($quarantined))->toContain(ComplianceEvaluator::LOT_IN_INSPECTION)
            ->and(nodeOf(graphOf('container', $this->a1->id), "container:{$this->a1->id}"))->toMatchArray([
                'gap' => true,
                'gapReasons' => [ComplianceEvaluator::LOT_BLOCKED],
            ]);
    });

    it('flags a container past its best-before date on the run date', function () {
        $batch = postedBatch('2026-04-01', $this->single, [$this->single->variants->first()->id => 1], [$this->a2->id => 100]);

        $graph = graphOf('batch', $batch->id);

        expect($this->compliance->batch($batch->fresh(['allocations.container', 'bottle'])))->toBe([ComplianceEvaluator::EXPIRED_AT_PRODUCTION])
            ->and(nodeOf($graph, "batch:{$batch->id}")['gapReasons'])->toBe([ComplianceEvaluator::EXPIRED_AT_PRODUCTION])
            ->and(collect($graph['edges'])->firstWhere('data.id', "container:{$this->a2->id}__batch:{$batch->id}")['data']['gap'])->toBeTrue();
    });

    it('does not flag a container used before its best-before date', function () {
        $batch = postedBatch('2026-02-20', $this->single, [$this->single->variants->first()->id => 1], [$this->a2->id => 100]);

        expect($this->compliance->batch($batch->fresh(['allocations.container', 'bottle'])))->toBe([]);
    });

    it('flags a printed lot number the backfill could not verify', function () {
        $batch = postedBatch('2026-02-10', $this->single, [$this->single->variants->first()->id => 1], [$this->a1->id => 100]);
        DB::table('production_batches')->where('id', $batch->id)->update(['printed_number_unverified' => true]);

        expect(nodeOf(graphOf('batch', $batch->id), "batch:{$batch->id}")['gapReasons'])->toBe([ComplianceEvaluator::UNVERIFIED_LOT_NUMBER]);
    });
});

describe('audit document', function () {
    it('lists every finding of a batch print as a flag', function () {
        $batch = postedBatch('2026-04-01', $this->single, [$this->single->variants->first()->id => 1], [$this->a2->id => 100]);

        $print = app(AuditDocumentPresenter::class)->printData(new TraceQuery('batch', entityId: $batch->id));

        expect($print['mode'])->toBe('batch')
            ->and($print['batches'])->toHaveCount(1)
            ->and($print['batches'][0]['containers'][0])->toMatchArray(['container_id' => $this->a2->id, 'grams' => 100.0, 'expired' => true])
            ->and($print['flags'])->toContain('Ansatz A-2: '.ComplianceEvaluator::EXPIRED_AT_PRODUCTION);
    });

    it('describes where a container went in its print', function () {
        postedBatch('2026-02-10', $this->single, [$this->single->variants->first()->id => 2], [$this->a1->id => 200]);

        $print = app(AuditDocumentPresenter::class)->printData(new TraceQuery('container', entityId: $this->a1->id));

        expect($print['rows'][0]['balance'])->toBe(['total' => 1000.0, 'trashed' => 0.0, 'used' => 200.0, 'free' => 800.0])
            ->and($print['rows'][0]['usage']->first())->toMatchArray(['product' => 'Product A', 'charge' => 'A-1', 'count' => 2, 'grams' => 200.0, 'percentage' => 100.0]);
    });
});

describe('MCP parity', function () {
    it('reports the same findings in the trace-charge tool as in the graph', function () {
        app(BlockLot::class)->execute($this->a1->lot, 'Laborbefund');
        $batch = postedBatch('2026-04-01', $this->single, [$this->single->variants->first()->id => 1], [$this->a2->id => 100]);

        $graphReasons = collect(graphOf('charge', 'A-1')['nodes'])->flatMap(fn (array $node) => $node['data']['gapReasons']);

        expect($graphReasons)->toContain(ComplianceEvaluator::LOT_BLOCKED);

        KisServer::tool(TraceChargeTool::class, ['charge' => 'A-1'])
            ->assertOk()
            ->assertSee(ComplianceEvaluator::LOT_BLOCKED)
            ->assertSee("Gebinde #{$this->a1->id}");

        KisServer::tool(TraceChargeTool::class, ['charge' => 'A-2'])
            ->assertOk()
            ->assertSee("Ansatz #{$batch->id}, Charge A-2")
            ->assertSee(ComplianceEvaluator::EXPIRED_AT_PRODUCTION);
    });
});

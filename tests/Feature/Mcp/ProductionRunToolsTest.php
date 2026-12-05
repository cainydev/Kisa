<?php

use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Models\StockContainer;
use App\Jobs\ProcessBillbeeOutboxEntry;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\CompleteProductionBatchTool;
use App\Mcp\Tools\CreateProductionRunTool;
use App\Mcp\Tools\GetProductionRunTool;
use App\Mcp\Tools\ListProductionRunsTool;
use App\Mcp\Tools\UpdateProductionBatchTool;
use App\Mcp\Tools\UploadBatchOutputStockTool;
use App\Models\Bottle;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->operator = operatorUser();

    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');

    // 60 % A, 40 % B, filled in 100 g and 250 g units.
    $this->blend = publishedProduct('Blend A', [$this->materialA->id => 60, $this->materialB->id => 40], [100, 250]);
    $this->single = publishedProduct('Product A', [$this->materialA->id => 100]);

    $supplier = Supplier::factory()->create();

    // Two containers of one lot of A, and one container of B.
    $this->containersA = app(ReceiveDelivery::class)->execute(
        supplierId: $supplier->id,
        deliveredDate: CarbonImmutable::parse('2026-11-02'),
        bioInspection: ['approved' => true],
        containers: [
            new ReceivedContainerInput(itemId: $this->materialA->id, charge: 'LOT-A', quantity: 150),
            new ReceivedContainerInput(itemId: $this->materialA->id, charge: 'LOT-A', quantity: 1000),
        ],
        recipientUserId: $this->operator->id,
    )->containers->sortBy('id')->values();

    $this->containerB = stockedContainer($this->materialB, 'LOT-B', 1000);
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * Plan a run of 2 × 100 g and 1 × 250 g of the blend: 270 g of A, 180 g of B.
 */
function planBlendRun(): ProductionBatch
{
    KisServer::actingAs(test()->operator)->tool(CreateProductionRunTool::class, [
        'date' => '2026-12-04',
        'outputs' => [
            ['product' => 'Blend A', 'size_grams' => 100, 'quantity' => 2],
            ['sku' => 'SKU-'.test()->blend->id.'-250', 'quantity' => 1],
        ],
    ])->assertOk();

    return ProductionBatch::query()->latest('id')->firstOrFail();
}

describe('planning a run', function () {
    it('creates one draft batch per product from product name + size and SKU', function () {
        KisServer::actingAs($this->operator)->tool(CreateProductionRunTool::class, [
            'outputs' => [
                ['product' => 'Blend A', 'size_grams' => 100, 'quantity' => 2],
                ['sku' => 'SKU-'.$this->blend->id.'-250', 'quantity' => 1],
                ['variant_id' => $this->single->variants->first()->id, 'quantity' => 3],
            ],
        ])
            ->assertOk()
            ->assertSee('Blend A')
            ->assertSee('270 g')
            ->assertSee('180 g');

        $run = Bottle::with('batches.outputs')->sole();

        expect($run->user_id)->toBe($this->operator->id)
            ->and($run->date->isToday())->toBeTrue()
            ->and($run->batches)->toHaveCount(2)
            ->and($run->batches->pluck('status')->unique()->all())->toBe([BatchStatus::Draft])
            ->and($run->batches->firstWhere('product_id', $this->blend->id)->outputs)->toHaveCount(2);
    });

    it('creates one batch per output when asked', function () {
        KisServer::actingAs($this->operator)->tool(CreateProductionRunTool::class, [
            'separate_batches' => true,
            'outputs' => [
                ['product' => 'Blend A', 'size_grams' => 100, 'quantity' => 2],
                ['product' => 'Blend A', 'size_grams' => 250, 'quantity' => 1],
            ],
        ])->assertOk();

        expect(ProductionBatch::count())->toBe(2);
    });

    it('writes nothing when one output cannot be resolved', function () {
        KisServer::actingAs($this->operator)->tool(CreateProductionRunTool::class, [
            'outputs' => [
                ['product' => 'Blend A', 'size_grams' => 100, 'quantity' => 2],
                ['product' => 'Blend A', 'size_grams' => 500, 'quantity' => 1],
            ],
        ])->assertHasErrors(['Position 2', '100 g', '250 g']);

        expect(Bottle::count())->toBe(0)
            ->and(ProductionBatch::count())->toBe(0);
    });

    it('asks for a size when a product has several variants', function () {
        KisServer::actingAs($this->operator)->tool(CreateProductionRunTool::class, [
            'outputs' => [['product' => 'Blend A', 'quantity' => 2]],
        ])->assertHasErrors(['size_grams']);
    });

    it('errors on an unknown SKU', function () {
        KisServer::actingAs($this->operator)->tool(CreateProductionRunTool::class, [
            'outputs' => [['sku' => 'NOPE', 'quantity' => 2]],
        ])->assertHasErrors(['NOPE']);
    });
});

describe('inspecting runs', function () {
    it('lists runs with their batch status summary', function () {
        planBlendRun();

        KisServer::tool(ListProductionRunsTool::class, ['date' => '2026-12-04'])
            ->assertOk()
            ->assertSee('2026-12-04')
            ->assertSee('Operator')
            ->assertSee('1 draft');

        KisServer::tool(ListProductionRunsTool::class, ['date' => '2026-01-01'])
            ->assertOk()
            ->assertSee('Keine Abfüllung');
    });

    it('shows batches, outputs, required grams and allocations', function () {
        $batch = planBlendRun();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['container_id' => $this->containerB->id]],
        ])->assertOk();

        KisServer::tool(GetProductionRunTool::class, ['production_run_id' => $batch->bottle_id])
            ->assertOk()
            ->assertSee("Ansatz #{$batch->id}")
            ->assertSee('SKU-'.$this->blend->id.'-100')
            ->assertSee('Material A (item '.$this->materialA->id.'): benötigt 270 g, zugewiesen 0 g')
            ->assertSee("Gebinde #{$this->containerB->id}, Charge LOT-B")
            ->assertSee('nicht hochgeladen');
    });

    it('errors on an unknown run', function () {
        KisServer::tool(GetProductionRunTool::class, ['production_run_id' => 999])->assertHasErrors();
    });
});

describe('allocating containers', function () {
    it('spreads a material over the open containers of a lot in order', function () {
        $batch = planBlendRun();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [
                ['charge' => 'LOT-A'],
                ['container_id' => $this->containerB->id],
            ],
        ])->assertOk()->assertSee('✓');

        $allocations = $batch->allocations()->orderBy('id')->get();

        expect($allocations->where('container_id', $this->containersA[0]->id)->sole()->actual_quantity)->toBe('150.000')
            ->and($allocations->where('container_id', $this->containersA[1]->id)->sole()->actual_quantity)->toBe('120.000')
            ->and($allocations->where('container_id', $this->containerB->id)->sole()->actual_quantity)->toBe('180.000');
    });

    it('takes explicit weighed grams for a split by container id and lot number', function () {
        $batch = planBlendRun();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [
                ['container_id' => $this->containersA[0]->id, 'actual_grams' => 100],
                ['container_id' => $this->containersA[1]->id, 'actual_grams' => 170.5],
            ],
        ])->assertOk();

        expect($batch->allocations()->sum('actual_quantity'))->toEqual(270.5);
    });

    it('asks which container when a lot number is ambiguous for explicit grams', function () {
        $batch = planBlendRun();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['charge' => 'LOT-A', 'actual_grams' => 270]],
        ])->assertHasErrors(["#{$this->containersA[0]->id} (150 g frei)", "#{$this->containersA[1]->id} (1.000 g frei)"]);
    });

    it('refuses a blocked lot', function () {
        $batch = planBlendRun();
        app(BlockLot::class)->execute($this->containerB->lot, 'Laborbefund');

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['charge' => 'LOT-B']],
        ])->assertHasErrors(['nicht freigegeben', 'blocked']);

        expect($batch->allocations()->count())->toBe(0);
    });

    it('refuses a container still in quarantine', function () {
        $batch = planBlendRun();
        $quarantined = app(ReceiveDelivery::class)->execute(
            supplierId: Supplier::factory()->create()->id,
            deliveredDate: CarbonImmutable::parse('2026-12-01'),
            bioInspection: ['approved' => false],
            containers: [new ReceivedContainerInput(itemId: $this->materialB->id, charge: 'LOT-Q', quantity: 500)],
            recipientUserId: $this->operator->id,
        )->containers->first();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['container_id' => $quarantined->id]],
        ])->assertHasErrors(['quality_inspection']);
    });

    it('warns about an expired best-before date and a non-organic container', function () {
        $batch = planBlendRun();
        $old = app(ReceiveDelivery::class)->execute(
            supplierId: Supplier::factory()->create()->id,
            deliveredDate: CarbonImmutable::parse('2026-01-02'),
            bioInspection: ['approved' => true],
            containers: [new ReceivedContainerInput(
                itemId: $this->materialB->id,
                charge: 'LOT-OLD',
                quantity: 500,
                bio: false,
                bestBefore: CarbonImmutable::parse('2026-11-30'),
            )],
            recipientUserId: $this->operator->id,
        )->containers->first();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['charge' => 'LOT-OLD']],
        ])
            ->assertOk()
            ->assertSee('MHD 30.11.2026 ist zum Abfülldatum 04.12.2026 abgelaufen')
            ->assertSee('nicht als Bio');

        expect($batch->allocations()->where('container_id', $old->id)->exists())->toBeTrue();
    });

    it('errors when the chosen containers do not cover the requirement', function () {
        $batch = planBlendRun();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['container_id' => $this->containersA[0]->id]],
        ])->assertHasErrors(['120 g']);
    });

    it('updates draft outputs', function () {
        $batch = planBlendRun();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'outputs' => [['product' => 'Blend A', 'size_grams' => 100, 'quantity' => 5]],
        ])->assertOk()->assertSee('benötigt 300 g');

        expect($batch->outputs()->sole()->quantity)->toBe(5);
    });
});

describe('completing a batch', function () {
    it('refuses a weighing variance, then posts it with allow_variance', function () {
        $batch = planBlendRun();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [
                ['container_id' => $this->containersA[1]->id, 'actual_grams' => 275],
                ['container_id' => $this->containerB->id],
            ],
        ])->assertOk()->assertSee('Abweichung');

        KisServer::tool(CompleteProductionBatchTool::class, ['batch_id' => $batch->id])
            ->assertHasErrors(['Material A: Rezept 270 g, gewogen 275 g', 'allow_variance: true']);

        expect($batch->fresh()->status)->toBe(BatchStatus::Draft);

        KisServer::actingAs($this->operator)->tool(CompleteProductionBatchTool::class, ['batch_id' => $batch->id, 'allow_variance' => true])
            ->assertOk()
            ->assertSee('CHARGE: '.$batch->fresh()->printed_lot_number);

        $batch->refresh();

        expect($batch->status)->toBe(BatchStatus::Posted)
            ->and($batch->is_generated_lot_number)->toBeTrue()
            ->and($batch->posted_by)->toBe($this->operator->id)
            ->and($batch->consumptionDocument->actor_source->value)->toBe('mcp')
            ->and(IntegrationOutbox::count())->toBe(0);
    });

    it('passes a single lot number through for a single-material batch', function () {
        KisServer::actingAs($this->operator)->tool(CreateProductionRunTool::class, [
            'date' => '2026-12-04',
            'outputs' => [['product' => 'Product A', 'quantity' => 1]],
        ])->assertOk();
        $batch = ProductionBatch::sole();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['container_id' => $this->containersA[1]->id]],
        ])->assertOk();

        KisServer::tool(CompleteProductionBatchTool::class, ['batch_id' => $batch->id])
            ->assertOk()
            ->assertSee('CHARGE: LOT-A')
            ->assertSee('Lieferanten-Charge');
    });

    it('blocks edits after posting', function () {
        $batch = planBlendRun();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['charge' => 'LOT-A'], ['charge' => 'LOT-B']],
        ])->assertOk();
        KisServer::tool(CompleteProductionBatchTool::class, ['batch_id' => $batch->id])->assertOk();

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'outputs' => [['product' => 'Blend A', 'size_grams' => 100, 'quantity' => 9]],
        ])->assertHasErrors(['Gebucht', 'nicht mehr geändert']);

        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['container_id' => $this->containerB->id, 'actual_grams' => 10]],
        ])->assertHasErrors(['Gebucht']);

        KisServer::tool(CompleteProductionBatchTool::class, ['batch_id' => $batch->id])->assertHasErrors();
    });
});

describe('uploading stock to Billbee', function () {
    it('queues the outputs of a posted batch once', function () {
        $batch = planBlendRun();
        KisServer::tool(UpdateProductionBatchTool::class, [
            'batch_id' => $batch->id,
            'allocations' => [['charge' => 'LOT-A'], ['charge' => 'LOT-B']],
        ])->assertOk();
        KisServer::tool(CompleteProductionBatchTool::class, ['batch_id' => $batch->id])->assertOk();

        KisServer::actingAs($this->operator)->tool(UploadBatchOutputStockTool::class, ['batch_id' => $batch->id])
            ->assertOk()
            ->assertSee('Einlagerung pending');

        expect(IntegrationOutbox::count())->toBe(2)
            ->and(IntegrationOutbox::pluck('status')->unique()->all())->toBe([OutboxStatus::Pending])
            ->and(IntegrationOutbox::first()->payload['lot_number'])->toBe($batch->fresh()->printed_lot_number);
        Queue::assertPushed(ProcessBillbeeOutboxEntry::class, 2);

        KisServer::tool(UploadBatchOutputStockTool::class, ['batch_id' => $batch->id])->assertOk();

        expect(IntegrationOutbox::count())->toBe(2);
    });

    it('refuses a batch that is not posted', function () {
        $batch = planBlendRun();

        KisServer::tool(UploadBatchOutputStockTool::class, ['batch_id' => $batch->id])
            ->assertHasErrors(['gebuchte']);
    });
});

describe('over the authenticated endpoint', function () {
    it('runs the conversational workflow through /mcp', function () {
        Passport::actingAs($this->operator, ['mcp:use']);

        $call = fn (string $tool, array $arguments) => $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ])->assertOk()->json('result');

        $created = $call('create-production-run-tool', [
            'date' => '2026-12-04',
            'outputs' => [['product' => 'Blend A', 'size_grams' => 100, 'quantity' => 2], ['product' => 'Blend A', 'size_grams' => 250, 'quantity' => 1]],
        ]);
        expect($created['isError'])->toBeFalse();

        $batch = ProductionBatch::sole();

        expect($call('update-production-batch-tool', [
            'batch_id' => $batch->id,
            'allocations' => [['charge' => 'LOT-A'], ['charge' => 'LOT-B']],
        ])['isError'])->toBeFalse();

        $completed = $call('complete-production-batch-tool', ['batch_id' => $batch->id]);

        expect($completed['isError'])->toBeFalse()
            ->and($completed['content'][0]['text'])->toContain('CHARGE: '.$batch->fresh()->printed_lot_number)
            ->and($batch->fresh()->posted_by)->toBe($this->operator->id);

        expect(StockContainer::find($this->containerB->id))->not->toBeNull();
    });
});

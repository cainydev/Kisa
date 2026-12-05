<?php

use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\CancelBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\MergeBatches;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\Actions\ReverseProductionBatch;
use App\Domain\Production\Actions\SplitBatch;
use App\Domain\Production\Actions\UpdateBatchOutputs;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Exceptions\InsufficientStockException;
use App\Domain\Stock\Models\StockDocument;
use App\Models\Bag;
use App\Models\BottlePosition;
use App\Models\Herb;
use App\Models\Ingredient;
use App\Models\Product;
use Illuminate\Database\QueryException;

beforeEach(function () {
    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');

    // 60 % A, 40 % B, filled in 100 g and 250 g units.
    $this->blend = publishedProduct('Blend A', [$this->materialA->id => 60, $this->materialB->id => 40], [100, 250]);
    $this->single = publishedProduct('Product A', [$this->materialA->id => 100]);

    $this->containerA1 = stockedContainer($this->materialA, 'A-1', 1000);
    $this->containerA2 = stockedContainer($this->materialA, 'A-2', 1000);
    $this->containerB1 = stockedContainer($this->materialB, 'B-1', 1000);

    $this->run = productionRun('2026-12-04');
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * A draft blend batch of 2 × 100 g and 1 × 250 g: 270 g of A and 180 g of B.
 */
function blendBatch(): ProductionBatch
{
    [$small, $large] = test()->blend->variants->sortBy('size')->values()->all();

    return app(CreateProductionBatch::class)->execute(test()->run, test()->blend, [
        new BatchOutputInput($small->id, 2),
        new BatchOutputInput($large->id, 1),
    ]);
}

function singleBatch(int $units = 3, ?Product $product = null): ProductionBatch
{
    $product ??= test()->single;

    return app(CreateProductionBatch::class)->execute(test()->run, $product, [new BatchOutputInput($product->variants->first()->id, $units)]);
}

/**
 * @param  array<int, array{0: Bag, 1: int|string, 2?: int|string}>  $draws  container, planned, actual
 */
function allocate(ProductionBatch $batch, Herb $material, array $draws): ProductionBatch
{
    return app(AllocateContainersToBatch::class)->execute($batch, $material->item_id, array_map(
        fn (array $draw): AllocationInput => new AllocationInput($draw[0]->id, $draw[1], $draw[2] ?? null),
        $draws,
    ));
}

function readyBlendBatch(): ProductionBatch
{
    $batch = app(ConfirmBatch::class)->execute(blendBatch());
    allocate($batch, test()->materialA, [[test()->containerA1, 270]]);

    return allocate($batch, test()->materialB, [[test()->containerB1, 180]]);
}

describe('lifecycle', function () {
    it('takes a batch from draft to posted with one balanced consumption document', function () {
        $draft = blendBatch();

        expect($draft->status)->toBe(BatchStatus::Draft)
            ->and($draft->outputs)->toHaveCount(2)
            ->and($draft->totalFillWeightThousandths())->toBe(450_000)
            ->and($draft->requiredMaterials())->toBe([$this->materialA->item_id => 270_000, $this->materialB->item_id => 180_000]);

        $confirmed = app(ConfirmBatch::class)->execute($draft);
        expect($confirmed->status)->toBe(BatchStatus::Confirmed);

        $inProgress = allocate($confirmed, $this->materialA, [[$this->containerA1, 270]]);
        expect($inProgress->status)->toBe(BatchStatus::InProgress);
        allocate($inProgress, $this->materialB, [[$this->containerB1, 180]]);

        $posted = app(PostProductionBatch::class)->execute($inProgress, operatorUser());
        $document = $posted->consumptionDocument;

        expect($posted->status)->toBe(BatchStatus::Posted)
            ->and($posted->posted_by)->toBe(operatorUser()->id)
            ->and($posted->posted_at)->not->toBeNull()
            ->and($document->type)->toBe(StockDocumentType::ProductionIssue)
            ->and($document->occurred_at->toDateString())->toBe('2026-12-04')
            ->and($document->reference->is($posted))->toBeTrue()
            ->and($document->entries)->toHaveCount(4)
            ->and(StockDocument::where('type', StockDocumentType::ProductionIssue->value)->count())->toBe(1)
            ->and(containerOnHand($this->containerA1))->toBe('730.000')
            ->and(containerOnHand($this->containerB1))->toBe('820.000');
    });

    it('mirrors the consumption into the legacy positions for the old readers', function () {
        $posted = app(PostProductionBatch::class)->execute(readyBlendBatch());

        $positions = BottlePosition::whereIn('id', $posted->outputs->pluck('legacy_bottle_position_id'))->get();

        expect($positions)->toHaveCount(2)
            ->and($positions->pluck('charge')->unique()->all())->toBe([$posted->printed_lot_number])
            ->and((float) Ingredient::whereIn('bottle_position_id', $positions->pluck('id'))->where('bag_id', $this->containerA1->id)->sum('amount'))->toBe(270.0)
            ->and((float) Ingredient::whereIn('bottle_position_id', $positions->pluck('id'))->where('bag_id', $this->containerB1->id)->sum('amount'))->toBe(180.0)
            ->and($positions->every(fn (BottlePosition $position): bool => $position->hasAllBags()))->toBeTrue();
    });

    it('splits one material over two containers of two lots', function () {
        $batch = app(ConfirmBatch::class)->execute(singleBatch(units: 5));
        allocate($batch, $this->materialA, [[$this->containerA1, 30], [$this->containerA2, 470]]);
        app(RecordStockLoss::class)->execute($this->containerA1, 970, StockMovementReason::Spillage);

        $posted = app(PostProductionBatch::class)->execute($batch);

        expect(containerOnHand($this->containerA1))->toBe('0.000')
            ->and(containerOnHand($this->containerA2))->toBe('530.000')
            ->and($posted->is_generated_lot_number)->toBeTrue()
            ->and($posted->printed_lot_number)->toBe('2612041')
            ->and($posted->provenance_lot_id)->toBeNull();
    });
});

describe('printed lot numbers', function () {
    it('passes the supplier lot number through for one material from one lot', function () {
        $first = app(ConfirmBatch::class)->execute(singleBatch());
        allocate($first, $this->materialA, [[$this->containerA1, 300]]);
        $first = app(PostProductionBatch::class)->execute($first);

        $second = app(ConfirmBatch::class)->execute(singleBatch(units: 1));
        allocate($second, $this->materialA, [[$this->containerA1, 100]]);
        $second = app(PostProductionBatch::class)->execute($second);

        expect($first->printed_lot_number)->toBe('A-1')
            ->and($first->is_generated_lot_number)->toBeFalse()
            ->and($first->generated_lot_number)->toBeNull()
            ->and($first->provenance_lot_id)->toBe($this->containerA1->lot_id)
            ->and($second->printed_lot_number)->toBe('A-1');
    });

    it('generates strictly increasing numbers for blends', function () {
        $first = app(PostProductionBatch::class)->execute(readyBlendBatch());
        $second = app(PostProductionBatch::class)->execute(readyBlendBatch());

        expect([$first->printed_lot_number, $second->printed_lot_number])->toBe(['2612041', '2612042'])
            ->and($first->generated_lot_number)->toBe('2612041')
            ->and($first->is_generated_lot_number)->toBeTrue();
    });

    it('enforces unique generated numbers in the database', function () {
        $posted = app(PostProductionBatch::class)->execute(readyBlendBatch());
        $other = blendBatch();

        expect(fn () => DB::table('production_batches')->where('id', $other->id)->update(['generated_lot_number' => $posted->generated_lot_number]))
            ->toThrow(QueryException::class);
    });
});

describe('weighed variance', function () {
    beforeEach(function () {
        $this->batch = app(ConfirmBatch::class)->execute(blendBatch());
        allocate($this->batch, $this->materialA, [[$this->containerA1, 270, '271.25']]);
        allocate($this->batch, $this->materialB, [[$this->containerB1, 180]]);
    });

    it('refuses more than half a unit off the recipe', function () {
        expect(fn () => app(PostProductionBatch::class)->execute($this->batch))
            ->toThrow(DomainException::class, 'benötigt 270.000, zugewiesen 271.250');

        expect($this->batch->fresh()->status)->toBe(BatchStatus::InProgress);
    });

    it('books the weighed quantity when the variance is accepted', function () {
        $posted = app(PostProductionBatch::class)->execute($this->batch, allowVariance: true);

        $allocation = $posted->allocations->firstWhere('bag_id', $this->containerA1->id);

        expect($allocation->planned_quantity)->toBe('270.000')
            ->and($allocation->actual_quantity)->toBe('271.250')
            ->and(containerOnHand($this->containerA1))->toBe('728.750');
    });

    it('accepts weighing within half a unit', function () {
        allocate($this->batch, $this->materialA, [[$this->containerA1, 270, '270.4']]);

        expect(app(PostProductionBatch::class)->execute($this->batch)->status)->toBe(BatchStatus::Posted);
    });
});

describe('quality and stock guards', function () {
    it('refuses to allocate a lot that is not released', function (string $status) {
        $batch = app(ConfirmBatch::class)->execute(singleBatch());
        $this->containerA1->lot->update(['status' => LotStatus::from($status)]);

        expect(fn () => allocate($batch, $this->materialA, [[$this->containerA1, 300]]))
            ->toThrow(DomainException::class, 'ist nicht freigegeben');
    })->with(['quality_inspection', 'blocked']);

    it('refuses to post when a lot was blocked after allocation', function () {
        $batch = app(ConfirmBatch::class)->execute(singleBatch());
        allocate($batch, $this->materialA, [[$this->containerA1, 300]]);
        app(BlockLot::class)->execute($this->containerA1->lot, 'Befund');

        expect(fn () => app(PostProductionBatch::class)->execute($batch))->toThrow(DomainException::class);

        expect($batch->fresh()->status)->toBe(BatchStatus::InProgress);
    });

    it('refuses to allocate more than a container holds', function () {
        $batch = app(ConfirmBatch::class)->execute(blendBatch());

        expect(fn () => allocate($batch, $this->materialA, [[$this->containerA1, '1000.001']]))
            ->toThrow(InsufficientStockException::class);
    });

    it('refuses to post with a recipe material missing', function () {
        $batch = app(ConfirmBatch::class)->execute(blendBatch());
        allocate($batch, $this->materialA, [[$this->containerA1, 270]]);

        expect(fn () => app(PostProductionBatch::class)->execute($batch))->toThrow(DomainException::class, 'kein Gebinde zugewiesen');
    });

    it('refuses containers of another material and materials outside the recipe', function () {
        $batch = app(ConfirmBatch::class)->execute(singleBatch());

        expect(fn () => allocate($batch, $this->materialA, [[$this->containerB1, 10]]))->toThrow(DomainException::class, 'enthält nicht')
            ->and(fn () => allocate($batch, $this->materialB, [[$this->containerB1, 10]]))->toThrow(DomainException::class, 'gehört nicht zum Rezept');
    });

    it('refuses to post a draft or confirm a batch without recipe', function () {
        expect(fn () => app(PostProductionBatch::class)->execute(blendBatch()))->toThrow(DomainException::class, 'kann nicht gebucht werden');

        $unpublished = productVariant('Product B', [$this->materialA->id => 100])->product;

        expect(fn () => app(ConfirmBatch::class)->execute(singleBatch(product: $unpublished)))->toThrow(DomainException::class, 'kein Rezept');
    });

    it('refuses outputs of another product', function () {
        expect(fn () => app(CreateProductionBatch::class)->execute($this->run, $this->single, [
            new BatchOutputInput($this->blend->variants->first()->id, 1),
        ]))->toThrow(DomainException::class, 'gehört nicht zum Produkt');
    });
});

describe('splitting and merging drafts', function () {
    it('splits an output into its own batch that gets its own number', function () {
        $batch = blendBatch();
        $large = $batch->outputs->firstWhere('quantity', 1);

        $split = app(SplitBatch::class)->execute($batch, [$large->id]);

        expect($split->status)->toBe(BatchStatus::Draft)
            ->and($split->outputs->pluck('id')->all())->toBe([$large->id])
            ->and($batch->fresh()->outputs)->toHaveCount(1);

        foreach ([$batch, $split] as $part) {
            $part = app(ConfirmBatch::class)->execute($part);
            $grams = $part->totalFillWeightThousandths() / 1000;
            allocate($part, $this->materialA, [[$this->containerA1, $grams * 0.6]]);
            allocate($part, $this->materialB, [[$this->containerB1, $grams * 0.4]]);
            app(PostProductionBatch::class)->execute($part);
        }

        expect(ProductionBatch::where('status', BatchStatus::Posted->value)->pluck('printed_lot_number')->sort()->values()->all())
            ->toBe(['2612041', '2612042']);
    });

    it('refuses to split everything, nothing or a confirmed batch', function () {
        $batch = blendBatch();

        expect(fn () => app(SplitBatch::class)->execute($batch, $batch->outputs->pluck('id')->all()))->toThrow(DomainException::class)
            ->and(fn () => app(SplitBatch::class)->execute($batch, []))->toThrow(DomainException::class)
            ->and(fn () => app(SplitBatch::class)->execute(app(ConfirmBatch::class)->execute($batch), [$batch->outputs->first()->id]))
            ->toThrow(DomainException::class, 'Nur ein Entwurf');
    });

    it('merges two drafts of a product and combines equal variants', function () {
        $target = blendBatch();
        $source = blendBatch();

        $merged = app(MergeBatches::class)->execute($target, $source);

        expect($merged->outputs->pluck('quantity')->sort()->values()->all())->toBe([2, 4])
            ->and(ProductionBatch::find($source->id))->toBeNull()
            ->and(BottlePosition::where('bottle_id', $this->run->id)->pluck('count')->sort()->values()->all())->toBe([2, 4]);
    });

    it('refuses to merge across products or with a confirmed batch', function () {
        expect(fn () => app(MergeBatches::class)->execute(blendBatch(), singleBatch()))->toThrow(DomainException::class, 'desselben Produkts')
            ->and(fn () => app(MergeBatches::class)->execute(blendBatch(), app(ConfirmBatch::class)->execute(blendBatch())))->toThrow(DomainException::class, 'Nur Entwürfe');
    });

    it('updates the outputs of a draft', function () {
        $batch = blendBatch();
        $small = $this->blend->variants->sortBy('size')->first();

        $updated = app(UpdateBatchOutputs::class)->execute($batch, [new BatchOutputInput($small->id, 7)]);

        expect($updated->outputs->map->only('variant_id', 'quantity')->all())->toBe([['variant_id' => $small->id, 'quantity' => 7]])
            ->and(BottlePosition::where('bottle_id', $this->run->id)->pluck('count')->all())->toBe([7]);
    });
});

describe('immutability and storno', function () {
    beforeEach(function () {
        $this->posted = app(PostProductionBatch::class)->execute(readyBlendBatch());
    });

    it('freezes a posted batch, its outputs and allocations', function () {
        $output = $this->posted->outputs->first();
        $allocation = $this->posted->allocations->first();

        expect(fn () => $this->posted->update(['note' => 'geändert']))->toThrow(LogicException::class)
            ->and(fn () => $this->posted->delete())->toThrow(LogicException::class)
            ->and(fn () => $output->update(['quantity' => 99]))->toThrow(LogicException::class)
            ->and(fn () => $output->delete())->toThrow(LogicException::class)
            ->and(fn () => $allocation->update(['actual_quantity' => 1]))->toThrow(LogicException::class)
            ->and(fn () => $allocation->delete())->toThrow(LogicException::class);

        $output->refresh()->update(['uploaded_to_external' => true]);
        expect($output->fresh()->uploaded_to_external)->toBeTrue();
    });

    it('reverses a posted batch back into its containers', function () {
        $reversed = app(ReverseProductionBatch::class)->execute($this->posted, operatorUser(), note: 'Fehlmischung');

        expect($reversed->status)->toBe(BatchStatus::Reversed)
            ->and($reversed->reversalDocument->type)->toBe(StockDocumentType::Reversal)
            ->and($reversed->reversalDocument->reverses_document_id)->toBe($this->posted->consumption_document_id)
            ->and(containerOnHand($this->containerA1))->toBe('1000.000')
            ->and(containerOnHand($this->containerB1))->toBe('1000.000')
            ->and(Ingredient::whereIn('bottle_position_id', $this->posted->outputs->pluck('legacy_bottle_position_id'))->count())->toBe(0)
            ->and(fn () => app(ReverseProductionBatch::class)->execute($reversed))->toThrow(DomainException::class);
    });

    it('refuses to reverse a batch already uploaded unless told to', function () {
        $this->posted->outputs->first()->update(['uploaded_to_external' => true]);

        expect(fn () => app(ReverseProductionBatch::class)->execute($this->posted))
            ->toThrow(DomainException::class, 'bereits extern eingelagerter');

        expect(app(ReverseProductionBatch::class)->execute($this->posted, allowSyncedOutputs: true)->status)->toBe(BatchStatus::Reversed);
    });
});

describe('cancelling', function () {
    it('cancels unposted batches without touching the ledger', function (Closure $batch) {
        $documents = StockDocument::count();

        $cancelled = app(CancelBatch::class)->execute($batch(), 'Doch nicht');

        expect($cancelled->status)->toBe(BatchStatus::Cancelled)
            ->and($cancelled->allocations()->count())->toBe(0)
            ->and($cancelled->outputs->pluck('legacy_bottle_position_id')->filter()->all())->toBe([])
            ->and(BottlePosition::where('bottle_id', $this->run->id)->count())->toBe(0)
            ->and(StockDocument::count())->toBe($documents);
    })->with([
        'draft' => [fn () => blendBatch()],
        'confirmed' => [fn () => app(ConfirmBatch::class)->execute(blendBatch())],
        'in progress' => [fn () => readyBlendBatch()],
    ]);

    it('refuses to cancel a posted batch', function () {
        expect(fn () => app(CancelBatch::class)->execute(app(PostProductionBatch::class)->execute(readyBlendBatch())))
            ->toThrow(DomainException::class, 'kann nicht abgebrochen werden');
    });
});

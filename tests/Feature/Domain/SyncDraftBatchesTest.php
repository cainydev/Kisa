<?php

use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\SyncDraftBatches;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;

beforeEach(function () {
    $this->material = materialNamed('Material A');
    $this->blend = publishedProduct('Blend A', [$this->material->id => 100], [100, 250]);
    $this->single = publishedProduct('Product A', [$this->material->id => 100]);
    [$this->small, $this->large] = $this->blend->variants->sortBy('size')->values()->all();
    $this->singleVariant = $this->single->variants->first();
    $this->container = stockedContainer($this->material, 'A-1', 5000);
    $this->run = productionRun('2026-12-04');
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * @param  array<int, int>  $positions  variant id => units, in the given order
 */
function syncRun(array $positions): void
{
    app(SyncDraftBatches::class)->execute(test()->run, collect($positions)
        ->map(fn (int $units, int $variantId): BatchOutputInput => new BatchOutputInput($variantId, $units))
        ->values()
        ->all());
}

/**
 * @return array<int, array<int, int>> product id => [variant id => units] over the run's drafts
 */
function draftOutputs(): array
{
    return ProductionBatch::query()->where('bottle_id', test()->run->id)->where('status', BatchStatus::Draft->value)->with('outputs')->get()
        ->groupBy('product_id')
        ->map(fn ($batches) => $batches->flatMap->outputs->pluck('quantity', 'variant_id')->sortKeys()->all())
        ->sortKeys()
        ->all();
}

it('opens one draft per product, with one output per size', function () {
    syncRun([$this->small->id => 2, $this->large->id => 1, $this->singleVariant->id => 3]);

    expect(ProductionBatch::count())->toBe(2)
        ->and(draftOutputs())->toBe([
            $this->blend->id => [$this->small->id => 2, $this->large->id => 1],
            $this->single->id => [$this->singleVariant->id => 3],
        ]);
});

it('adds up repeated positions of one variant', function () {
    app(SyncDraftBatches::class)->execute($this->run, [new BatchOutputInput($this->small->id, 2), new BatchOutputInput($this->small->id, 3)]);

    expect(draftOutputs())->toBe([$this->blend->id => [$this->small->id => 5]]);
});

it('leaves an unchanged draft and its allocations alone', function () {
    syncRun([$this->small->id => 2]);
    $draft = ProductionBatch::sole();
    app(AllocateContainersToBatch::class)->execute($draft, $this->material->id, [new AllocationInput($this->container->id, 200)]);
    $updatedAt = $draft->fresh()->updated_at;

    $this->travel(1)->minutes();
    syncRun([$this->small->id => 2, $this->singleVariant->id => 1]);

    expect($draft->fresh()->allocations)->toHaveCount(1)
        ->and($draft->fresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and(ProductionBatch::count())->toBe(2);
});

it('updates a changed draft in place', function () {
    syncRun([$this->small->id => 2]);
    $draft = ProductionBatch::sole();

    syncRun([$this->small->id => 4, $this->large->id => 1]);

    expect(ProductionBatch::sole()->id)->toBe($draft->id)
        ->and(draftOutputs())->toBe([$this->blend->id => [$this->small->id => 4, $this->large->id => 1]]);
});

it('folds several drafts of one product into the first when they change', function () {
    $first = app(CreateProductionBatch::class)->execute($this->run, $this->blend, [new BatchOutputInput($this->small->id, 1)]);
    app(CreateProductionBatch::class)->execute($this->run, $this->blend, [new BatchOutputInput($this->large->id, 1)]);

    syncRun([$this->small->id => 1, $this->large->id => 1]);
    expect(ProductionBatch::count())->toBe(2);

    syncRun([$this->small->id => 2, $this->large->id => 1]);

    expect(ProductionBatch::sole()->id)->toBe($first->id)
        ->and(draftOutputs())->toBe([$this->blend->id => [$this->small->id => 2, $this->large->id => 1]]);
});

it('deletes drafts whose product is gone', function () {
    syncRun([$this->small->id => 2, $this->singleVariant->id => 1]);

    syncRun([$this->singleVariant->id => 1]);

    expect(draftOutputs())->toBe([$this->single->id => [$this->singleVariant->id => 1]]);
});

it('never touches confirmed batches', function () {
    $confirmed = app(ConfirmBatch::class)->execute(app(CreateProductionBatch::class)->execute($this->run, $this->blend, [new BatchOutputInput($this->small->id, 1)]));

    syncRun([$this->small->id => 3]);

    expect($confirmed->fresh()->status)->toBe(BatchStatus::Confirmed)
        ->and($confirmed->fresh()->outputs->sole()->quantity)->toBe(1)
        ->and(draftOutputs())->toBe([$this->blend->id => [$this->small->id => 3]]);
});

it('refuses a non-positive quantity or an unknown variant and changes nothing', function () {
    syncRun([$this->small->id => 2]);

    expect(fn () => syncRun([$this->small->id => 0]))->toThrow(DomainException::class, 'positiv')
        ->and(fn () => syncRun([999 => 1]))->toThrow(DomainException::class, 'gibt es nicht')
        ->and(draftOutputs())->toBe([$this->blend->id => [$this->small->id => 2]]);
});

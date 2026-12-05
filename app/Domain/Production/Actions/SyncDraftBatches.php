<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Models\Bottle;
use App\Models\Product;
use App\Models\Variant;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Make a run's draft batches match a flat list of positions (variant ×
 * units), as the run's form edits them. Per product:
 *
 *  - unchanged positions leave its drafts (and their allocations) alone,
 *  - new positions open one draft batch,
 *  - changed positions update its draft, merging extra drafts into it first,
 *  - positions that are gone delete its drafts.
 *
 * Confirmed, in-progress, posted and cancelled batches are never touched.
 */
class SyncDraftBatches
{
    public function __construct(
        private CreateProductionBatch $create,
        private UpdateBatchOutputs $update,
        private MergeBatches $merge,
    ) {}

    /**
     * @param  list<BatchOutputInput>  $positions
     *
     * @throws DomainException when a position is invalid
     */
    public function execute(Bottle $run, array $positions): void
    {
        foreach ($positions as $position) {
            if ($position->quantity <= 0) {
                throw new DomainException("Die Stückzahl muss positiv sein, nicht {$position->quantity}.");
            }
        }

        DB::transaction(function () use ($run, $positions): void {
            $variants = Variant::query()->whereKey(array_map(fn (BatchOutputInput $position): int => $position->variantId, $positions))->get()->keyBy('id');

            foreach ($positions as $position) {
                if (! $variants->has($position->variantId)) {
                    throw new DomainException("Variante #{$position->variantId} gibt es nicht.");
                }
            }

            $wanted = collect($positions)
                ->groupBy(fn (BatchOutputInput $position): int => $variants->get($position->variantId)->product_id)
                ->map(fn (Collection $group): array => $this->totals($group));

            $drafts = ProductionBatch::query()
                ->where('bottle_id', $run->id)
                ->where('status', BatchStatus::Draft->value)
                ->with('outputs')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy('product_id');

            foreach ($drafts->keys()->merge($wanted->keys())->unique() as $productId) {
                $this->syncProduct($run, (int) $productId, $wanted->get($productId, []), $drafts->get($productId, collect()));
            }
        });
    }

    /**
     * @param  array<int, int>  $wanted  variant id => units
     * @param  Collection<int, ProductionBatch>  $drafts
     */
    private function syncProduct(Bottle $run, int $productId, array $wanted, Collection $drafts): void
    {
        $current = $this->totals($drafts->flatMap(fn (ProductionBatch $batch) => $batch->outputs)
            ->map(fn (BatchOutput $output): BatchOutputInput => new BatchOutputInput($output->variant_id, $output->quantity)));

        if ($wanted === $current) {
            return;
        }

        if ($wanted === []) {
            $drafts->each(fn (ProductionBatch $batch) => $this->delete($batch));

            return;
        }

        $inputs = collect($wanted)->map(fn (int $quantity, int $variantId): BatchOutputInput => new BatchOutputInput($variantId, $quantity))->values()->all();

        if ($drafts->isEmpty()) {
            $this->create->execute($run, Product::query()->findOrFail($productId), $inputs);

            return;
        }

        $target = $drafts->first();
        $drafts->skip(1)->each(fn (ProductionBatch $extra) => $this->merge->execute($target, $extra));
        $this->update->execute($target, $inputs);
    }

    /**
     * Units per variant, sorted by variant id so two lists compare equal.
     *
     * @param  Collection<int, BatchOutputInput>  $positions
     * @return array<int, int>
     */
    private function totals(Collection $positions): array
    {
        return $positions
            ->groupBy(fn (BatchOutputInput $position): int => $position->variantId)
            ->map(fn (Collection $group): int => $group->sum(fn (BatchOutputInput $position): int => $position->quantity))
            ->sortKeys()
            ->all();
    }

    private function delete(ProductionBatch $batch): void
    {
        $batch->allocations()->get()->each->delete();
        $batch->outputs()->get()->each->delete();
        $batch->delete();
    }
}

<?php

namespace App\Mcp\Concerns;

use App\Domain\Catalog\Models\Item;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Support\Thousandths;
use App\Support\Weight;
use Illuminate\Support\Collection;

/**
 * Shared wording for the production tools, so every tool names materials and
 * reports required versus weighed grams the same way.
 */
trait PresentsProductionBatches
{
    /**
     * Relations a batch needs for the presenters below.
     *
     * @return list<string>
     */
    protected function batchRelations(): array
    {
        return [
            'product',
            'outputs.variant',
            'recipeVersion.lines.item',
            'allocations.lot',
            'allocations.container',
            'allocations.item',
        ];
    }

    protected function materialName(?Item $item, int $itemId): string
    {
        return $item?->name ?? "Rohstoff #{$itemId}";
    }

    /**
     * Required versus weighed grams per material of the batch's recipe.
     *
     * @return Collection<int, array{item_id: int, name: string, required: int, allocated: int}>
     */
    protected function materialBalance(ProductionBatch $batch): Collection
    {
        if ($batch->recipeVersion === null) {
            return collect();
        }

        $required = $batch->requiredMaterials();
        $allocated = $batch->allocatedMaterials();

        return $batch->recipeVersion->lines->map(fn ($line): array => [
            'item_id' => $line->item_id,
            'name' => $this->materialName($line->item, $line->item_id),
            'required' => $required[$line->item_id] ?? 0,
            'allocated' => $allocated[$line->item_id] ?? 0,
        ])->values();
    }

    /**
     * Materials whose weighed grams differ from the recipe by more than the tolerance.
     *
     * @return Collection<int, array{item_id: int, name: string, required: int, allocated: int}>
     */
    protected function varianceLines(ProductionBatch $batch, int $tolerance): Collection
    {
        return $this->materialBalance($batch)
            ->filter(fn (array $line): bool => $line['allocated'] > 0 && abs($line['allocated'] - $line['required']) > $tolerance)
            ->values();
    }

    protected function grams(int $thousandths): string
    {
        return Weight::exact($thousandths);
    }

    protected function gramsOf(int|float|string|null $quantity): string
    {
        return Weight::exact(Thousandths::parse($quantity ?? 0));
    }
}

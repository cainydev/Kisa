<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\DTOs\RecipeLineInput;
use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Models\Item;
use App\Domain\Catalog\Models\RecipeVersion;
use App\Models\Product;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The single write path for product recipes. Publishing supersedes the active
 * version with a new immutable one; publishing the recipe that is already
 * active is a no-op. During the transition the legacy herb_product pivot is
 * dual-written so every existing reader sees the same recipe.
 */
class PublishRecipeVersion
{
    private const PERCENTAGE_PRECISION = 3;

    private const SUM_TOLERANCE = 0.01;

    /**
     * @param  list<RecipeLineInput>  $lines
     *
     * @throws DomainException when the recipe is empty, has duplicates, unknown
     *                         or non-ingredient items, or does not sum to 100 %
     */
    public function execute(Product $product, array $lines, ?User $actor = null, ?string $note = null): RecipeVersion
    {
        return DB::transaction(function () use ($product, $lines, $actor, $note): RecipeVersion {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            $ingredients = $this->ingredientItems($lines);
            $shares = $this->validatedShares($lines);

            $current = $locked->recipeVersions()
                ->whereNull('superseded_at')
                ->with('lines')
                ->orderByDesc('version')
                ->first();

            if ($current !== null && $this->sharesOf($current) === $shares) {
                $this->syncLegacyPivot($locked, $shares, $ingredients);
                $product->unsetRelation('herbs')->unsetRelation('recipeIngredients');

                return $current;
            }

            $now = now();
            $current?->update(['superseded_at' => $now]);

            $version = $locked->recipeVersions()->create([
                'version' => ($current->version ?? 0) + 1,
                'valid_from' => $now,
                'created_by' => $actor?->id,
                'note' => $note,
            ]);

            foreach ($shares as $itemId => $percentage) {
                $version->lines()->create(['item_id' => $itemId, 'percentage' => $percentage]);
            }

            $this->syncLegacyPivot($locked, $shares, $ingredients);
            $product->unsetRelation('herbs')->unsetRelation('recipeIngredients');

            return $version->load('lines');
        });
    }

    /**
     * @param  list<RecipeLineInput>  $lines
     * @return array<int, float> item id => percentage, sorted by item id
     */
    private function validatedShares(array $lines): array
    {
        $shares = [];

        foreach ($lines as $line) {
            if (array_key_exists($line->itemId, $shares)) {
                throw new DomainException("Recipe lists item #{$line->itemId} more than once.");
            }

            $percentage = round((float) $line->percentage, self::PERCENTAGE_PRECISION);

            if ($percentage <= 0 || $percentage > 100) {
                throw new DomainException("Recipe share for item #{$line->itemId} must be above 0 and at most 100 %, got {$percentage} %.");
            }

            $shares[$line->itemId] = $percentage;
        }

        $sum = array_sum($shares);

        if (abs($sum - 100.0) > self::SUM_TOLERANCE) {
            throw new DomainException('Recipe shares must sum to 100 %, got '.number_format($sum, 3).' %.');
        }

        ksort($shares);

        return $shares;
    }

    /**
     * Load the referenced items, keyed by id, and make sure each one is a raw
     * material that can be mirrored into the legacy pivot.
     *
     * @param  list<RecipeLineInput>  $lines
     * @return Collection<int, Item>
     */
    private function ingredientItems(array $lines): Collection
    {
        if ($lines === []) {
            throw new DomainException('A recipe needs at least one ingredient.');
        }

        $ids = array_map(fn (RecipeLineInput $line): int => $line->itemId, $lines);
        $items = Item::query()->with('herb')->whereKey($ids)->get()->keyBy('id');

        foreach (array_unique($ids) as $id) {
            $item = $items->get($id);

            if ($item === null) {
                throw new DomainException("Recipe item #{$id} does not exist.");
            }

            if ($item->type !== ItemType::RawMaterial || $item->herb === null) {
                throw new DomainException("Item #{$id} is not a raw material and cannot be a recipe ingredient.");
            }
        }

        return $items;
    }

    /**
     * @return array<int, float>
     */
    private function sharesOf(RecipeVersion $version): array
    {
        $shares = $version->lines
            ->mapWithKeys(fn ($line): array => [$line->item_id => round((float) $line->percentage, self::PERCENTAGE_PRECISION)])
            ->all();

        ksort($shares);

        return $shares;
    }

    /**
     * @param  array<int, float>  $shares
     * @param  Collection<int, Item>  $ingredients
     */
    private function syncLegacyPivot(Product $product, array $shares, Collection $ingredients): void
    {
        $pivot = [];

        foreach ($shares as $itemId => $percentage) {
            $pivot[$ingredients->get($itemId)->herb->id] = ['percentage' => $percentage];
        }

        $product->herbs()->sync($pivot);
    }
}

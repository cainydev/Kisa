<?php

namespace App\Models;

use App\Domain\Catalog\Models\Item;
use App\Domain\Catalog\Models\RecipeLine;
use App\Domain\Catalog\Models\RecipeVersion;
use App\Domain\Production\Models\ProductionBatch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;

/**
 * Represents a final product.
 * Has many variants, a product type and recipe ingredients.
 */
class Product extends Model
{
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'synonyms' => 'array',
    ];

    /**
     * The finished-good items of the variants are named after the product.
     */
    protected static function booted(): void
    {
        static::updated(function (self $product): void {
            if ($product->wasChanged('name')) {
                $product->variants()->with('item')->get()->each(
                    fn (Variant $variant) => $variant->item?->update(['name' => trim("{$product->name} {$variant->size} g")])
                );
            }
        });
    }

    /**
     * The type of product
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(ProductType::class, 'product_type_id');
    }

    /**
     * The variants of the product.
     */
    public function variants(): HasMany
    {
        return $this->hasMany(Variant::class);
    }

    /**
     * Every published revision of this product's recipe.
     */
    public function recipeVersions(): HasMany
    {
        return $this->hasMany(RecipeVersion::class);
    }

    /**
     * The recipe version currently in force, i.e. not yet superseded.
     */
    public function activeRecipeVersion(): HasOne
    {
        return $this->hasOne(RecipeVersion::class)->ofMany(
            ['version' => 'max'],
            fn ($query) => $query->whereNull('superseded_at'),
        );
    }

    /**
     * The materials of the recipe in force, largest share first, each with
     * its share in `recipe_percentage`. Empty without a published recipe.
     *
     * @return Collection<int, Item>
     */
    public function recipeMaterials(): Collection
    {
        $lines = $this->activeRecipeVersion?->lines()->with('item')->get() ?? collect();

        return $lines
            ->filter(fn (RecipeLine $line): bool => $line->item !== null)
            ->map(fn (RecipeLine $line): Item => $line->item->setAttribute('recipe_percentage', (float) $line->percentage))
            ->sortBy([['recipe_percentage', 'desc'], ['name', 'asc']])
            ->values();
    }

    /**
     * Every batch mixed of this product.
     */
    public function productionBatches(): HasMany
    {
        return $this->hasMany(ProductionBatch::class);
    }

    public function labels(): MorphMany
    {
        return $this->morphMany(Label::class, 'labelable');
    }
}

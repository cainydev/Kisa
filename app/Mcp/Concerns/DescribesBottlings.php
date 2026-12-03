<?php

namespace App\Mcp\Concerns;

use App\Models\Bottle;
use App\Models\BottlePosition;
use App\Models\Ingredient;

trait DescribesBottlings
{
    protected function bottlingData(Bottle $bottle): array
    {
        $bottle->loadMissing(['user', 'positions.variant.product.recipeIngredients', 'positions.ingredients.bag']);

        return [
            'bottling_id' => $bottle->id,
            'date' => $bottle->date->toDateString(),
            'user_id' => $bottle->user_id,
            'operator' => $bottle->user?->name,
            'finished' => $bottle->positions->isNotEmpty() && $bottle->finished(),
            'positions' => $bottle->positions->sortBy('id')->map($this->positionData(...))->values()->all(),
        ];
    }

    protected function positionData(BottlePosition $position): array
    {
        $position->loadMissing(['variant.product.recipeIngredients', 'ingredients.bag']);

        return [
            'position_id' => $position->id,
            'bottling_id' => $position->bottle_id,
            'variant_id' => $position->variant_id,
            'sku' => $position->variant->sku,
            'product' => $position->variant->product->name,
            'size_grams' => $position->variant->size,
            'count' => (int) $position->count,
            'charge' => $position->charge,
            'bottled' => $position->hasAllBags(),
            'uploaded' => (bool) $position->uploaded,
            'ingredients' => $position->ingredients->map(fn (Ingredient $ingredient) => [
                'herb_id' => $ingredient->herb_id,
                'bag_id' => $ingredient->bag_id,
                'amount_grams' => $ingredient->amount,
                'bag_charge' => $ingredient->bag?->charge,
                'bag_best_before' => $ingredient->bag?->bestbefore?->toDateString(),
            ])->values()->all(),
        ];
    }
}

<?php

namespace App\Domain\Catalog\DTOs;

/**
 * One requested line of a recipe to publish: an ingredient item and its share.
 */
readonly class RecipeLineInput
{
    public function __construct(
        public int $itemId,
        public float|string $percentage,
    ) {}
}

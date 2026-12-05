<?php

namespace App\Domain\Production\DTOs;

/**
 * Produce this many units of one variant in a batch.
 */
readonly class BatchOutputInput
{
    public function __construct(
        public int $variantId,
        public int $quantity,
    ) {}
}

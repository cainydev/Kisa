<?php

namespace App\Domain\Production\DTOs;

/**
 * Draw from one container for a batch: the quantity the recipe planned and
 * the quantity actually weighed out (defaults to the planned one).
 */
readonly class AllocationInput
{
    public function __construct(
        public int $containerId,
        public int|float|string $plannedQuantity,
        public int|float|string|null $actualQuantity = null,
    ) {}
}

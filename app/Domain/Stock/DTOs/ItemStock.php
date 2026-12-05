<?php

namespace App\Domain\Stock\DTOs;

/**
 * One item's physical stock in its base unit: what may be used
 * (unrestricted, in the warehouse), what waits in quarantine, and both.
 */
readonly class ItemStock
{
    public function __construct(
        public int $itemId,
        public float $unrestricted = 0.0,
        public float $quarantined = 0.0,
    ) {}

    public function total(): float
    {
        return round($this->unrestricted + $this->quarantined, 3);
    }
}

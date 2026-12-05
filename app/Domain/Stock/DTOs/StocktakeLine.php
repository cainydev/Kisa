<?php

namespace App\Domain\Stock\DTOs;

use App\Domain\Stock\Models\StockDocument;

/**
 * One counted position of a stocktake and what was booked for it. All
 * quantities are integer thousandths of the item's base unit.
 */
readonly class StocktakeLine
{
    public function __construct(
        public string $label,
        public string $unit,
        public int $expected,
        public int $counted,
        public bool $closed = false,
        public ?StockDocument $document = null,
        public ?int $containerId = null,
        public ?int $itemId = null,
    ) {}

    public function delta(): int
    {
        return $this->counted - $this->expected;
    }

    public function changed(): bool
    {
        return $this->delta() !== 0 || $this->closed;
    }
}

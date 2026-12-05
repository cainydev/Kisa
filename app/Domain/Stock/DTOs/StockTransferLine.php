<?php

namespace App\Domain\Stock\DTOs;

/**
 * Move a positive quantity of one item (and lot/container) between two locations.
 */
readonly class StockTransferLine
{
    public function __construct(
        public int $itemId,
        public int|float|string $quantity,
        public int $fromLocationId,
        public int $toLocationId,
        public ?int $lotId = null,
        public ?int $containerId = null,
    ) {}
}

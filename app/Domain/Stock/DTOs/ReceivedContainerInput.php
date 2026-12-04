<?php

namespace App\Domain\Stock\DTOs;

use Carbon\CarbonInterface;

/**
 * One container as it arrives in a delivery: a raw-material item, the
 * supplier's lot number, and the quantity in the item's base unit.
 */
readonly class ReceivedContainerInput
{
    public function __construct(
        public int $itemId,
        public string $charge,
        public int|float|string $quantity,
        public bool $bio = true,
        public string $specification = '',
        public ?CarbonInterface $bestBefore = null,
        public ?CarbonInterface $steamed = null,
    ) {}
}

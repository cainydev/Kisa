<?php

namespace App\Domain\Stock\DTOs;

use Carbon\CarbonInterface;

/**
 * One sack as it arrives in a delivery.
 */
readonly class ReceivedBagInput
{
    public function __construct(
        public int $herbId,
        public string $charge,
        public int|float|string $sizeGrams,
        public bool $bio = true,
        public string $specification = '',
        public ?CarbonInterface $bestBefore = null,
        public ?CarbonInterface $steamed = null,
    ) {}
}

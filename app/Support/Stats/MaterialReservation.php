<?php

namespace App\Support\Stats;

/**
 * How much of one raw material (grams) or packaging item (pieces) is already
 * promised to customers: sold products that still have to be produced. The
 * quantity is in the item's base unit despite the historic name. Broken down
 * per product so the table can explain where the number comes from.
 */
final readonly class MaterialReservation
{
    /**
     * @param  list<array{variant: string, missing: int, grams: float}>  $lines
     */
    public function __construct(
        public float $grams = 0,
        public array $lines = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->grams <= 0;
    }
}

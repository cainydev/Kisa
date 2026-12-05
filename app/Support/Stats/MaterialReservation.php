<?php

namespace App\Support\Stats;

/**
 * Grams of one raw material already promised to customers: sold products that still
 * have to be produced. Broken down per product so the table can explain where
 * the number comes from.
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

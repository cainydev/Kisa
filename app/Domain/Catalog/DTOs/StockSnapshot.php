<?php

namespace App\Domain\Catalog\DTOs;

use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use Carbon\CarbonImmutable;

/**
 * A point-in-time stock figure for an Item, tagged with where it came from.
 */
readonly class StockSnapshot
{
    public function __construct(
        public float $quantity,
        public UnitOfMeasure $unit,
        public StockSource $source,
        public ?CarbonImmutable $asOf = null,
    ) {}

    public function isExternal(): bool
    {
        return $this->source === StockSource::External;
    }

    public function isLedger(): bool
    {
        return $this->source === StockSource::Ledger;
    }
}

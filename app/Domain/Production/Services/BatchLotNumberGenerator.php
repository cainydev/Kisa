<?php

namespace App\Domain\Production\Services;

use App\Domain\Shared\Services\SequenceGenerator;
use Carbon\CarbonInterface;

/**
 * Generated lot numbers for mixed or multi-lot batches: the production date
 * (ymd) followed by that day's sequence, e.g. 2612041, 2612042. The sequence
 * row is locked, so concurrent postings never share a number.
 */
class BatchLotNumberGenerator
{
    public function __construct(private SequenceGenerator $sequences) {}

    public function nextForDate(CarbonInterface $date): string
    {
        $prefix = $date->format('ymd');

        return $this->sequences->nextFormatted("batch_charge:{$prefix}", $prefix);
    }
}

<?php

namespace App\Domain\Stock\DTOs;

/**
 * What the historical ledger backfill posted, and which legacy anomalies it
 * had to book.
 */
readonly class BackfillReport
{
    public function __construct(
        public bool $alreadyBackfilled = false,
        public int $bagsProcessed = 0,
        public int $receiptsPosted = 0,
        public int $consumptionsPosted = 0,
        public int $discardsPosted = 0,
        public int $discardRoundings = 0,
        public int $derivedAmountDrifts = 0,
        public int $unattributedDraws = 0,
        public int $negativeTrashedSkipped = 0,
        public int $unrecordedDiscardsClosed = 0,
        public string $adjustmentGrams = '0.000',
    ) {}

    /**
     * @return array<string, bool|int|string>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}

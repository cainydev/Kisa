<?php

namespace App\Domain\Production\DTOs;

/**
 * What the historical batch backfill created and which printed lot numbers
 * it could not verify.
 */
readonly class BatchBackfillReport
{
    public function __construct(
        public bool $alreadyBackfilled = false,
        public int $batchesCreated = 0,
        public int $postedBatches = 0,
        public int $draftBatches = 0,
        public int $outputsMigrated = 0,
        public int $allocationsMigrated = 0,
        public int $verifiedPassthroughs = 0,
        public int $unverifiedNumbers = 0,
        public int $generatedNumbers = 0,
        public int $legacyCollisions = 0,
    ) {}

    /**
     * @return array<string, bool|int>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}

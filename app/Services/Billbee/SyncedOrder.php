<?php

namespace App\Services\Billbee;

/**
 * What syncing one Billbee order changed locally.
 */
readonly class SyncedOrder
{
    /**
     * @param  list<int>  $touchedVariantIds
     */
    public function __construct(
        public bool $created,
        public int $positionsSynced,
        public int $positionsSkipped,
        public array $touchedVariantIds,
    ) {}
}

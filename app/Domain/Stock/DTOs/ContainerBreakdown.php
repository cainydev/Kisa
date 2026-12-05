<?php

namespace App\Domain\Stock\DTOs;

/**
 * Where a container's received quantity went, from the ledger: booked as
 * lost (trashed), drawn into production or corrected (used), and still in
 * stock (free). initial = trashed + used + free.
 */
readonly class ContainerBreakdown
{
    public function __construct(
        public int $containerId,
        public float $initial,
        public float $trashed,
        public float $used,
        public float $free,
    ) {}

    /**
     * The free share of the initial quantity, 0–100.
     */
    public function freePercentage(): float
    {
        return $this->initial > 0 ? max(0.0, min(100.0, $this->free / $this->initial * 100)) : 0.0;
    }

    /**
     * @return array{total: float, trashed: float, used: float, free: float}
     */
    public function toArray(): array
    {
        return [
            'total' => $this->initial,
            'trashed' => $this->trashed,
            'used' => $this->used,
            'free' => $this->free,
        ];
    }
}

<?php

namespace App\Domain\Reporting\DTOs;

use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Integration\Enums\OutboxStatus;
use Carbon\CarbonImmutable;

/**
 * The daily briefing: everything that needs a person's attention today, in
 * one snapshot shared by the dashboard and the MCP server.
 */
readonly class OperationalStatus
{
    /**
     * @param  list<array{outbox_id: int, batch_id: ?int, bottle_id: ?int, product: string, variant: ?string, quantity: int, status: OutboxStatus, error: ?string, updated_at: ?CarbonImmutable}>  $failedUploads
     * @param  array{containers: int, awaiting_inspection: int, delivery_ids: list<int>, blocked_lots: int}  $quarantine
     * @param  list<array{container_id: int, charge: string, item: string, bestbefore: CarbonImmutable, remaining: float, expired: bool}>  $expiringContainers
     * @param  list<array{item_id: int, name: string, unit: UnitOfMeasure, stock: float, reserved: float, shortfall: float, depletion: ?CarbonImmutable}>  $criticalItems
     * @param  list<array{bottle_id: int, date: CarbonImmutable, description: ?string, posted: int, total: int}>  $openRuns
     */
    public function __construct(
        public array $failedUploads,
        public array $quarantine,
        public array $expiringContainers,
        public array $criticalItems,
        public array $openRuns,
    ) {}

    public function expiredCount(): int
    {
        return count(array_filter($this->expiringContainers, fn (array $row): bool => $row['expired']));
    }

    public function expiringSoonCount(): int
    {
        return count($this->expiringContainers) - $this->expiredCount();
    }

    /**
     * How many distinct things need attention; open runs are work in
     * progress, not alerts, and do not count.
     */
    public function alertCount(): int
    {
        return count($this->failedUploads)
            + $this->quarantine['containers']
            + count($this->expiringContainers)
            + count($this->criticalItems);
    }

    public function hasAlerts(): bool
    {
        return $this->alertCount() > 0;
    }
}

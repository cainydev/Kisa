<?php

namespace App\Domain\Traceability\Services;

use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockContainer;
use App\Models\Delivery;
use Carbon\CarbonImmutable;

/**
 * The organic and quality checks an audit runs on every link of a trace.
 * Each method returns the human-readable findings for one entity; an empty
 * list means it passes. The graph, the print view and the MCP trace all ask
 * here, so they can never disagree.
 */
class ComplianceEvaluator
{
    public const NO_SNAPSHOT = 'Lieferung ohne Kontrollstellen-Snapshot';

    public const CERTIFICATE_NOT_VALID = 'Zertifikat am Lieferdatum nicht gültig';

    public const NOT_RELEASED = 'Lieferung nicht freigegeben';

    public const CERTIFICATE_MISSING = 'Zertifikat fehlt';

    public const OPEN_FINDINGS = 'Offene Punkte in der Eingangskontrolle';

    public const NOT_ORGANIC = 'Gebinde nicht als Bio erfasst';

    public const NO_DELIVERY = 'Gebinde keiner Lieferung zugeordnet';

    public const LOT_BLOCKED = 'Charge gesperrt';

    public const LOT_IN_INSPECTION = 'Charge in Qualitätsprüfung';

    public const LOT_NOT_ORGANIC = 'Charge nicht als Bio geführt';

    public const EXPIRED_AT_PRODUCTION = 'MHD bei Abfüllung überschritten';

    public const UNVERIFIED_LOT_NUMBER = 'Chargennummer nicht verifiziert';

    /**
     * The certificate frozen onto the delivery: a control body, a certificate
     * number, and a validity covering the delivery date.
     *
     * @return list<string>
     */
    public function certificate(Delivery $delivery): array
    {
        $snapshot = $delivery->certificate_snapshot ?? [];

        if (blank($snapshot['control_body_code'] ?? null)) {
            return [self::NO_SNAPSHOT];
        }

        $date = $delivery->delivered_date !== null ? CarbonImmutable::parse($delivery->delivered_date)->startOfDay() : null;
        $from = filled($snapshot['valid_from'] ?? null) ? CarbonImmutable::parse($snapshot['valid_from'])->startOfDay() : null;
        $until = filled($snapshot['valid_until'] ?? null) ? CarbonImmutable::parse($snapshot['valid_until'])->endOfDay() : null;

        $covers = $date !== null && ($from === null || $date->gte($from)) && ($until === null || $date->lte($until));

        return blank($snapshot['certificate_number'] ?? null) || ! $covers ? [self::CERTIFICATE_NOT_VALID] : [];
    }

    /**
     * The goods-inbound inspection and the documents of the delivery.
     *
     * @return list<string>
     */
    public function delivery(Delivery $delivery): array
    {
        $inspection = $delivery->bioInspection();
        $findings = [];

        if (! $inspection->isApproved()) {
            $findings[] = self::NOT_RELEASED;
        }

        if (! $delivery->getFirstMedia('certificate')) {
            $findings[] = self::CERTIFICATE_MISSING;
        }

        if ($inspection->openFindingCount() > 0) {
            $findings[] = self::OPEN_FINDINGS;
        }

        return $findings;
    }

    /**
     * Whether the delivery's goods may flow on: released without open findings.
     */
    public function deliveryPasses(Delivery $delivery): bool
    {
        $inspection = $delivery->bioInspection();

        return $inspection->isApproved() && $inspection->openFindingCount() === 0;
    }

    /**
     * The container itself and its lot's usage status.
     *
     * @return list<string>
     */
    public function container(StockContainer $container): array
    {
        $findings = [];

        if (! $container->bio) {
            $findings[] = self::NOT_ORGANIC;
        }

        if ($container->delivery_id === null) {
            $findings[] = self::NO_DELIVERY;
        }

        return [...$findings, ...($container->lot !== null ? $this->lot($container->lot) : [])];
    }

    /**
     * @return list<string>
     */
    public function lot(Lot $lot): array
    {
        return array_values(array_filter([
            $lot->status === LotStatus::Blocked ? self::LOT_BLOCKED : null,
            $lot->status === LotStatus::QualityInspection ? self::LOT_IN_INSPECTION : null,
            $lot->is_organic ? null : self::LOT_NOT_ORGANIC,
        ]));
    }

    /**
     * A posted batch: containers past their best-before date on the run date,
     * and a printed lot number the historical backfill could not verify.
     * Needs allocations.container and bottle loaded.
     *
     * @return list<string>
     */
    public function batch(ProductionBatch $batch): array
    {
        $findings = [];

        if ($this->expiredAllocations($batch) !== []) {
            $findings[] = self::EXPIRED_AT_PRODUCTION;
        }

        if ($batch->printed_number_unverified) {
            $findings[] = self::UNVERIFIED_LOT_NUMBER;
        }

        return $findings;
    }

    /**
     * The allocations whose container was past its best-before date on the run date.
     *
     * @return list<BatchAllocation>
     */
    public function expiredAllocations(ProductionBatch $batch): array
    {
        $runDate = $batch->bottle?->date !== null ? CarbonImmutable::parse($batch->bottle->date)->startOfDay() : null;

        if ($runDate === null) {
            return [];
        }

        return $batch->allocations
            ->filter(fn (BatchAllocation $allocation): bool => $allocation->container?->bestbefore !== null
                && CarbonImmutable::parse($allocation->container->bestbefore)->lt($runDate))
            ->values()
            ->all();
    }
}

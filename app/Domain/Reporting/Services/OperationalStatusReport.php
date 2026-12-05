<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Reporting\DTOs\OperationalStatus;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Models\Bottle;
use App\Services\Stats\DepletionForecast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What needs attention right now, read the same way for the dashboard and
 * for agents: Billbee pushes that failed or need review, quarantined stock,
 * expired or soon expiring containers, items about to run out, and runs with
 * batches still to post. A fixed number of grouped queries, however much
 * data there is.
 */
class OperationalStatusReport
{
    /** Containers expiring within this many days are flagged. */
    public const EXPIRY_WARNING_DAYS = 30;

    /** Items running out within this many days are critical. */
    public const CRITICAL_DAYS = 14;

    /** At most this many critical items, most urgent first. */
    public const CRITICAL_LIMIT = 10;

    public function __construct(private DepletionForecast $depletion) {}

    public function build(): OperationalStatus
    {
        return new OperationalStatus(
            failedUploads: $this->failedUploads(),
            quarantine: $this->quarantine(),
            expiringContainers: $this->expiringContainers(),
            criticalItems: $this->criticalItems(),
            openRuns: $this->openRuns(),
        );
    }

    /**
     * @return list<array{outbox_id: int, batch_id: ?int, bottle_id: ?int, product: string, variant: ?string, quantity: int, status: OutboxStatus, error: ?string, updated_at: ?CarbonImmutable}>
     */
    public function failedUploads(): array
    {
        $entries = IntegrationOutbox::query()
            ->where('type', IntegrationOutbox::TYPE_BILLBEE_STOCK_PUSH)
            ->whereIn('status', [OutboxStatus::NeedsReview->value, OutboxStatus::Failed->value])
            ->orderByDesc('updated_at')
            ->get();

        $outputs = BatchOutput::query()
            ->with(['batch:id,bottle_id,product_id', 'batch.product:id,name', 'variant'])
            ->whereKey($entries->map(fn (IntegrationOutbox $entry): ?int => $entry->payload['batch_output_id'] ?? null)->filter()->unique()->values())
            ->get()
            ->keyBy('id');

        return $entries->map(function (IntegrationOutbox $entry) use ($outputs): array {
            $output = $outputs->get($entry->payload['batch_output_id'] ?? 0);

            return [
                'outbox_id' => $entry->id,
                'batch_id' => $output?->production_batch_id,
                'bottle_id' => $output?->batch?->bottle_id,
                'product' => $output?->batch?->product?->name ?? 'Unbekanntes Produkt',
                'variant' => $output?->variant?->name,
                'quantity' => (int) ($entry->payload['quantity'] ?? $output?->quantity ?? 0),
                'status' => $entry->status,
                'error' => $entry->last_error,
                'updated_at' => $entry->updated_at?->toImmutable(),
            ];
        })->values()->all();
    }

    /**
     * Open containers with stock in quarantine: how many, which deliveries
     * still wait for their inbound inspection, and how many lots are blocked.
     *
     * @return array{containers: int, awaiting_inspection: int, delivery_ids: list<int>, blocked_lots: int}
     */
    public function quarantine(): array
    {
        $rows = StockBalance::query()
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_balances.location_id')
            ->join('stock_containers', 'stock_containers.id', '=', 'stock_balances.container_id')
            ->join('lots', 'lots.id', '=', 'stock_balances.lot_id')
            ->where('stock_locations.code', LocationCode::Quarantine->value)
            ->where('stock_balances.quantity_on_hand', '>', 0)
            ->where('stock_containers.status', ContainerStatus::Open->value)
            ->distinct()
            ->select(['stock_containers.id as container_id', 'stock_containers.delivery_id', 'lots.id as lot_id', 'lots.status as lot_status'])
            ->toBase()
            ->get();

        $inspection = $rows->where('lot_status', LotStatus::QualityInspection->value);

        return [
            'containers' => $rows->pluck('container_id')->unique()->count(),
            'awaiting_inspection' => $inspection->pluck('container_id')->unique()->count(),
            'delivery_ids' => $inspection->pluck('delivery_id')->filter()->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all(),
            'blocked_lots' => $rows->where('lot_status', LotStatus::Blocked->value)->pluck('lot_id')->unique()->count(),
        ];
    }

    /**
     * Open containers with stock whose best-before date has passed or falls
     * within the warning window, soonest first.
     *
     * @return list<array{container_id: int, charge: string, item: string, bestbefore: CarbonImmutable, remaining: float, expired: bool}>
     */
    public function expiringContainers(): array
    {
        $today = CarbonImmutable::today();

        return StockContainer::query()
            ->open()
            ->with('item:id,name')
            ->whereNotNull('bestbefore')
            ->whereDate('bestbefore', '<=', $today->addDays(self::EXPIRY_WARNING_DAYS)->toDateString())
            ->select('stock_containers.*')
            ->addSelect(['remaining_quantity' => StockQuery::remainingSubquery('stock_containers.id')])
            ->orderBy('bestbefore')
            ->orderBy('id')
            ->get()
            ->filter(fn (StockContainer $container): bool => (float) $container->remaining_quantity > 0)
            ->map(fn (StockContainer $container): array => [
                'container_id' => $container->id,
                'charge' => (string) $container->charge,
                'item' => $container->item?->name ?? 'Gebinde',
                'bestbefore' => CarbonImmutable::parse($container->bestbefore),
                'remaining' => round((float) $container->remaining_quantity, 3),
                'expired' => CarbonImmutable::parse($container->bestbefore)->lt($today),
            ])
            ->values()
            ->all();
    }

    /**
     * Raw materials and packaging that cannot cover their open orders or run
     * out within the given window (the critical window by default), most
     * urgent (biggest shortfall, then soonest) first.
     *
     * @return list<array{item_id: int, name: string, unit: UnitOfMeasure, stock: float, reserved: float, shortfall: float, depletion: ?CarbonImmutable}>
     */
    public function criticalItems(int $limit = self::CRITICAL_LIMIT, int $withinDays = self::CRITICAL_DAYS): array
    {
        return $this->depletion->materials($withinDays)
            ->map(fn (array $row): array => [
                'item_id' => $row['item']->id,
                'name' => $row['item']->displayName(),
                'unit' => $row['item']->base_unit,
                'stock' => round($row['stock'], 3),
                'reserved' => round($row['reserved'], 3),
                'shortfall' => round(max($row['reserved'] - $row['stock'], 0.0), 3),
                'depletion' => $row['depletion'],
            ])
            ->sortBy([
                fn (array $a, array $b): int => $b['shortfall'] <=> $a['shortfall'],
                fn (array $a, array $b): int => $a['depletion'] <=> $b['depletion'],
            ])
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * Production runs that still have draft, confirmed or in-progress
     * batches, newest first, with how many of their non-cancelled batches
     * exist (total_batches) and are posted (posted_batches).
     *
     * @return Builder<Bottle>
     */
    public static function openRunsQuery(): Builder
    {
        $open = [BatchStatus::Draft->value, BatchStatus::Confirmed->value, BatchStatus::InProgress->value];

        return Bottle::query()
            ->whereHas('batches', fn (Builder $batches) => $batches->whereIn('status', $open))
            ->with('batches.product:id,name')
            ->withCount([
                'batches as total_batches' => fn (Builder $batches) => $batches->whereNotIn('status', [BatchStatus::Cancelled->value, BatchStatus::Reversed->value]),
                'batches as posted_batches' => fn (Builder $batches) => $batches->where('status', BatchStatus::Posted->value),
            ])
            ->orderByDesc('date')
            ->orderByDesc('id');
    }

    /**
     * @return list<array{bottle_id: int, date: CarbonImmutable, description: ?string, posted: int, total: int}>
     */
    public function openRuns(): array
    {
        return self::openRunsQuery()
            ->get()
            ->map(fn (Bottle $run): array => [
                'bottle_id' => $run->id,
                'date' => CarbonImmutable::parse($run->date),
                'description' => $run->displayDescription(),
                'posted' => (int) $run->posted_batches,
                'total' => (int) $run->total_batches,
            ])
            ->values()
            ->all();
    }
}

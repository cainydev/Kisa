<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The day-to-day pulse shown at the top of the dashboard: open orders,
 * recent production and how raw-material stock is used up and restocked.
 * Every figure is one grouped query; quantities are raw materials in grams,
 * reversals netted against what they reverse.
 */
class DashboardMetrics
{
    /** Paid orders older than this are not counted as waiting. */
    public const OPEN_ORDER_DAYS = 30;

    /**
     * Paid, not yet shipped orders, with new paid orders per day over the
     * last week.
     *
     * @return array{orders: int, positions: int, daily: list<int>}
     */
    public function openOrders(): array
    {
        $today = CarbonImmutable::today();

        $open = Order::query()
            ->whereNotNull('paid_at')
            ->whereNull('shipped_at')
            ->where('date', '>=', $today->subDays(self::OPEN_ORDER_DAYS))
            ->withCount('positions')
            ->get(['id']);

        $perDay = Order::query()
            ->whereNotNull('paid_at')
            ->where('date', '>=', $today->subDays(6))
            ->selectRaw('DATE(date) as day, COUNT(*) as orders')
            ->groupBy('day')
            ->toBase()
            ->pluck('orders', 'day');

        return [
            'orders' => $open->count(),
            'positions' => (int) $open->sum('positions_count'),
            'daily' => $this->days(7)->map(fn (string $day): int => (int) $perDay->get($day, 0))->all(),
        ];
    }

    /**
     * Raw materials consumed by production over the last seven days against
     * the seven before, per day, plus the batches posted this week.
     *
     * @return array{grams: float, previous_grams: float, batches: int, daily: list<float>}
     */
    public function production(): array
    {
        $today = CarbonImmutable::today();
        $flow = $this->dailyFlow($today->subDays(13));
        $thisWeek = $this->days(7)->map(fn (string $day): float => $flow->get($day)['consumption'] ?? 0.0);
        $lastWeek = $this->days(14)->take(7)->sum(fn (string $day): float => $flow->get($day)['consumption'] ?? 0.0);

        return [
            'grams' => round($thisWeek->sum(), 3),
            'previous_grams' => round($lastWeek, 3),
            'batches' => ProductionBatch::query()
                ->where('status', BatchStatus::Posted->value)
                ->where('posted_at', '>=', $today->subDays(6))
                ->count(),
            'daily' => $thisWeek->values()->all(),
        ];
    }

    /**
     * Raw materials consumed and received per ISO week, oldest first.
     *
     * @return array{labels: list<string>, consumption: list<float>, receipts: list<float>}
     */
    public function stockFlow(int $weeks = 8): array
    {
        $start = CarbonImmutable::today()->startOfWeek()->subWeeks($weeks - 1);
        $flow = $this->dailyFlow($start);
        $buckets = collect(range(0, $weeks - 1))->map(fn (int $offset): CarbonImmutable => $start->addWeeks($offset));

        $sum = fn (CarbonImmutable $week, string $key): float => round($flow
            ->filter(fn (array $day, string $date): bool => $date >= $week->toDateString() && $date < $week->addWeek()->toDateString())
            ->sum($key), 3);

        return [
            'labels' => $buckets->map(fn (CarbonImmutable $week): string => 'KW '.$week->isoWeek)->all(),
            'consumption' => $buckets->map(fn (CarbonImmutable $week): float => $sum($week, 'consumption'))->all(),
            'receipts' => $buckets->map(fn (CarbonImmutable $week): float => $sum($week, 'receipts'))->all(),
        ];
    }

    /**
     * Grams of raw material consumed and received per day since $from.
     *
     * @return Collection<string, array{consumption: float, receipts: float}>
     */
    private function dailyFlow(CarbonImmutable $from): Collection
    {
        $effectiveType = 'CASE WHEN documents.type = ? THEN reversed.type ELSE documents.type END';

        return StockLedgerEntry::query()
            ->join('stock_documents as documents', 'documents.id', '=', 'stock_ledger_entries.stock_document_id')
            ->leftJoin('stock_documents as reversed', 'reversed.id', '=', 'documents.reverses_document_id')
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_ledger_entries.location_id')
            ->join('items', 'items.id', '=', 'stock_ledger_entries.item_id')
            ->where('stock_locations.type', LocationType::Internal->value)
            ->where('items.type', ItemType::RawMaterial->value)
            ->where('stock_ledger_entries.occurred_at', '>=', $from->toDateTimeString())
            ->selectRaw('DATE(stock_ledger_entries.occurred_at) as day')
            ->selectRaw("SUM(CASE WHEN {$effectiveType} = ? THEN stock_ledger_entries.quantity ELSE 0 END) as consumption", [StockDocumentType::Reversal->value, StockDocumentType::ProductionIssue->value])
            ->selectRaw("SUM(CASE WHEN {$effectiveType} = ? THEN stock_ledger_entries.quantity ELSE 0 END) as receipts", [StockDocumentType::Reversal->value, StockDocumentType::Receipt->value])
            ->groupBy('day')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->day => [
                'consumption' => -Thousandths::parse($row->consumption ?? 0) / Thousandths::SCALE,
                'receipts' => Thousandths::parse($row->receipts ?? 0) / Thousandths::SCALE,
            ]]);
    }

    /**
     * The last $count days as Y-m-d, oldest first, ending today.
     *
     * @return Collection<int, string>
     */
    private function days(int $count): Collection
    {
        $today = CarbonImmutable::today();

        return collect(range($count - 1, 0))->map(fn (int $ago): string => $today->subDays($ago)->toDateString());
    }
}

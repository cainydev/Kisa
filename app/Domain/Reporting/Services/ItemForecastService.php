<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Catalog\Models\Item;
use App\Domain\Reporting\Models\ItemForecast;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Domain\Stock\Services\StockQuery;
use App\Domain\Stock\Support\Thousandths;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Rebuilds the forecasts of everything our ledger stocks (raw materials and
 * packaging) from the stock ledger: daily usage
 * (production issues and losses, net of reversals), the exact stock level per
 * day, and the usage rates the reorder projection runs on.
 */
class ItemForecastService
{
    /** Days the forecast rate looks back before falling back to the all-time average. */
    public const RECENT_DAYS = 90;

    public function __construct(private StockQuery $stock) {}

    /**
     * Regenerate every raw material and packaging item, or only the given ones.
     *
     * @param  iterable<int>|null  $itemIds
     * @param  (Closure(int): void)|null  $afterEach  called with each item id once its forecast is saved
     */
    public function generate(?iterable $itemIds = null, ?Closure $afterEach = null): int
    {
        $start = ForecastWindow::start();
        $end = CarbonImmutable::today();

        $ids = $itemIds === null
            ? Item::query()->stockable()->orderBy('id')->pluck('id')
            : collect($itemIds)->map(fn ($id): int => (int) $id)->values();

        $ids->chunk(100)->each(function (Collection $chunk) use ($start, $end, $afterEach): void {
            $daily = $this->dailyMovements($chunk, $start);
            $opening = $this->openingLevels($chunk, $start);
            $live = $this->stock->onHandByItem($chunk);

            foreach ($chunk as $itemId) {
                $this->save($itemId, $daily->get($itemId, collect()), (float) $opening->get($itemId, 0.0), $live->get($itemId)?->total() ?? 0.0, $start, $end);

                if ($afterEach !== null) {
                    $afterEach($itemId);
                }
            }
        });

        return $ids->count();
    }

    /**
     * @param  Collection<string, array{usage: float, net: float}>  $days
     */
    private function save(int $itemId, Collection $days, float $opening, float $liveStock, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $usage = $days->map(fn (array $day): float => round($day['usage'], 3))->filter(fn (float $grams): bool => $grams != 0.0);

        $level = $opening;
        $stock = [$start->toDateString() => round($opening, 3)];

        foreach ($days->sortKeys() as $date => $day) {
            $level += $day['net'];
            $stock[$date] = round(max($level, 0.0), 3);
        }

        $totalDays = max($start->diffInDays($end) + 1, 1);
        $recentStart = $start->max($end->subDays(self::RECENT_DAYS - 1));
        $recentDays = max($recentStart->diffInDays($end) + 1, 1);
        $recentKey = $recentStart->toDateString();

        $allTime = $usage->sum() / $totalDays;
        $recent = $usage->filter(fn (float $grams, string $date): bool => $date >= $recentKey)->sum() / $recentDays;
        $rate = $recent > 0 ? $recent : $allTime;
        $averages = ForecastWindow::periodAverages($usage->all(), $start, $end);

        ItemForecast::query()->updateOrCreate(['item_id' => $itemId], [
            'window_start' => $start,
            'window_end' => $end,
            'generated_at' => now(),
            'usage_series' => $usage->sortKeys()->all(),
            'stock_series' => $stock,
            'total_usage' => round($usage->sum(), 3),
            'avg_daily_usage' => $allTime,
            'avg_weekly_usage' => $averages['weekly'],
            'avg_monthly_usage' => $averages['monthly'],
            'forecast_daily_usage' => $rate,
            'depletion_date' => ItemForecast::depletion($liveStock, $rate)?->toDateString(),
        ]);
    }

    /**
     * Per item and day since the window start: usage (outflow to production
     * and losses, reversals netted) and the net change of internal stock.
     *
     * @param  Collection<int, int>  $itemIds
     * @return Collection<int, Collection<string, array{usage: float, net: float}>>
     */
    private function dailyMovements(Collection $itemIds, CarbonImmutable $start): Collection
    {
        return $this->internalEntries($itemIds)
            ->where('stock_ledger_entries.occurred_at', '>=', $start->toDateTimeString())
            ->groupBy('stock_ledger_entries.item_id', 'day')
            ->selectRaw('stock_ledger_entries.item_id as item_id, DATE(stock_ledger_entries.occurred_at) as day')
            ->selectRaw(
                'SUM(CASE WHEN (CASE WHEN documents.type = ? THEN reversed.type ELSE documents.type END) IN (?, ?) THEN stock_ledger_entries.quantity ELSE 0 END) as usage_quantity',
                [StockDocumentType::Reversal->value, StockDocumentType::ProductionIssue->value, StockDocumentType::Loss->value],
            )
            ->selectRaw('SUM(stock_ledger_entries.quantity) as net_quantity')
            ->toBase()
            ->get()
            ->groupBy('item_id')
            ->mapWithKeys(fn (Collection $rows, $itemId): array => [(int) $itemId => $rows->mapWithKeys(fn (object $row): array => [
                (string) $row->day => [
                    'usage' => -$this->grams($row->usage_quantity),
                    'net' => $this->grams($row->net_quantity),
                ],
            ])]);
    }

    /**
     * Internal stock per item before the window start.
     *
     * @param  Collection<int, int>  $itemIds
     * @return Collection<int, float>
     */
    private function openingLevels(Collection $itemIds, CarbonImmutable $start): Collection
    {
        return $this->internalEntries($itemIds)
            ->where('stock_ledger_entries.occurred_at', '<', $start->toDateTimeString())
            ->groupBy('stock_ledger_entries.item_id')
            ->selectRaw('stock_ledger_entries.item_id as item_id, SUM(stock_ledger_entries.quantity) as quantity')
            ->toBase()
            ->pluck('quantity', 'item_id')
            ->mapWithKeys(fn ($quantity, $itemId): array => [(int) $itemId => $this->grams($quantity)]);
    }

    /**
     * @param  Collection<int, int>  $itemIds
     */
    private function internalEntries(Collection $itemIds): Builder
    {
        return StockLedgerEntry::query()
            ->join('stock_documents as documents', 'documents.id', '=', 'stock_ledger_entries.stock_document_id')
            ->leftJoin('stock_documents as reversed', 'reversed.id', '=', 'documents.reverses_document_id')
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_ledger_entries.location_id')
            ->where('stock_locations.type', LocationType::Internal->value)
            ->whereIn('stock_ledger_entries.item_id', $itemIds->all());
    }

    private function grams(int|float|string|null $quantity): float
    {
        return $quantity === null ? 0.0 : Thousandths::parse($quantity) / Thousandths::SCALE;
    }
}

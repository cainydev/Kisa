<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Reporting\Models\ItemForecast;
use App\Models\OrderPosition;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Rebuilds the finished-good forecasts from the order history: units sold
 * per day, the stock level rebuilt backwards from Billbee's stock, and the
 * recent sales rate production planning runs on. Keyed by the variant's item.
 */
class VariantForecastService
{
    /** Months the forecast rate looks back. */
    public const RECENT_MONTHS = 6;

    /**
     * @param  iterable<int>|null  $variantIds
     */
    public function generate(?iterable $variantIds = null): int
    {
        $start = ForecastWindow::start();
        $end = CarbonImmutable::today();

        $count = 0;

        Variant::query()
            ->when($variantIds !== null, fn ($query) => $query->whereKey(collect($variantIds)->all()))
            ->select(['id', 'item_id', 'stock'])
            ->setEagerLoads([])
            ->chunkById(200, function (Collection $variants) use ($start, $end, &$count): void {
                $sales = $this->dailySales($variants->pluck('id'), $start);
                $restocks = $this->dailyRestocks($variants->pluck('id'), $start);

                foreach ($variants as $variant) {
                    $this->save($variant, $sales->get($variant->id, collect()), $restocks->get($variant->id, collect()), $start, $end);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * @param  Collection<string, float>  $sales
     * @param  Collection<string, float>  $restocks
     */
    private function save(Variant $variant, Collection $sales, Collection $restocks, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $current = (float) ($variant->stock ?? 0);

        $changes = $restocks->keys()->merge($sales->keys())->unique()
            ->mapWithKeys(fn (string $date): array => [$date => ($restocks[$date] ?? 0) - ($sales[$date] ?? 0)]);

        $totalDays = max($start->diffInDays($end) + 1, 1);
        $recentStart = $start->max($end->subMonths(self::RECENT_MONTHS));
        $recentDays = max($recentStart->diffInDays($end) + 1, 1);
        $recentKey = $recentStart->toDateString();
        $rate = $sales->filter(fn (float $units, string $date): bool => $date >= $recentKey)->sum() / $recentDays;
        $averages = ForecastWindow::periodAverages($sales->all(), $start, $end);

        ItemForecast::query()->updateOrCreate(['item_id' => $variant->item_id], [
            'window_start' => $start,
            'window_end' => $end,
            'generated_at' => now(),
            'usage_series' => $sales->sortKeys()->all(),
            'stock_series' => ForecastWindow::levelsBackwards($changes, $current, $start, $end),
            'total_usage' => $sales->sum(),
            'avg_daily_usage' => $sales->sum() / $totalDays,
            'avg_weekly_usage' => $averages['weekly'],
            'avg_monthly_usage' => $averages['monthly'],
            'forecast_daily_usage' => $rate,
            'depletion_date' => ItemForecast::depletion($current, $rate)?->toDateString(),
        ]);
    }

    /**
     * Units sold per variant and day, dated by the order date.
     *
     * @param  Collection<int, int>  $variantIds
     * @return Collection<int, Collection<string, float>>
     */
    private function dailySales(Collection $variantIds, CarbonImmutable $start): Collection
    {
        return OrderPosition::query()
            ->join('orders', 'order_positions.order_id', '=', 'orders.id')
            ->whereIn('order_positions.variant_id', $variantIds->all())
            ->where('orders.date', '>=', $start->toDateTimeString())
            ->groupBy('order_positions.variant_id', 'day')
            ->selectRaw('order_positions.variant_id as variant_id, DATE(orders.date) as day, SUM(order_positions.quantity) as total')
            ->toBase()
            ->get()
            ->groupBy('variant_id')
            ->mapWithKeys(fn (Collection $rows, $variantId): array => [(int) $variantId => $rows->mapWithKeys(fn (object $row): array => [(string) $row->day => (float) $row->total])]);
    }

    /**
     * Units produced and added to the external stock per variant and day,
     * dated by the production run.
     *
     * @param  Collection<int, int>  $variantIds
     * @return Collection<int, Collection<string, float>>
     */
    private function dailyRestocks(Collection $variantIds, CarbonImmutable $start): Collection
    {
        return BatchOutput::query()
            ->join('production_batches', 'production_batches.id', '=', 'batch_outputs.production_batch_id')
            ->join('bottles', 'bottles.id', '=', 'production_batches.bottle_id')
            ->whereIn('batch_outputs.variant_id', $variantIds->all())
            ->where('production_batches.status', BatchStatus::Posted->value)
            ->where('batch_outputs.uploaded_to_external', true)
            ->where('bottles.date', '>=', $start->toDateTimeString())
            ->groupBy('batch_outputs.variant_id', 'day')
            ->selectRaw('batch_outputs.variant_id as variant_id, DATE(bottles.date) as day, SUM(batch_outputs.quantity) as total')
            ->toBase()
            ->get()
            ->groupBy('variant_id')
            ->mapWithKeys(fn (Collection $rows, $variantId): array => [(int) $variantId => $rows->mapWithKeys(fn (object $row): array => [(string) $row->day => (float) $row->total])]);
    }
}

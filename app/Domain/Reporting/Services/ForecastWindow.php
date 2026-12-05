<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Stock\Models\StockLedgerEntry;
use App\Models\Order;
use App\Support\Stats\TimeSeriesQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The shared history window of all forecasts: from the first recorded stock
 * movement or order up to today.
 */
final class ForecastWindow
{
    public static function start(): CarbonImmutable
    {
        $earliest = collect([
            StockLedgerEntry::query()->min('occurred_at'),
            Order::query()->min('date'),
        ])->filter()->min();

        return $earliest !== null ? CarbonImmutable::parse($earliest)->startOfDay() : CarbonImmutable::today();
    }

    /**
     * Rebuild a level backwards from today's value through the daily changes,
     * keeping only days it changed plus both window ends. Clamped at zero.
     *
     * @param  Collection<string, float>  $dailyChanges  Y-m-d => signed change
     * @return array<string, float>
     */
    public static function levelsBackwards(Collection $dailyChanges, float $current, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $levels = [$end->toDateString() => $current];
        $value = $current;

        foreach ($dailyChanges->sortKeysDesc() as $date => $change) {
            $levels[$date] = $value;
            $value = max($value - $change, 0);
        }

        $levels[$start->toDateString()] ??= $value;
        ksort($levels);

        return $levels;
    }

    /**
     * Average per week over the last 52 weeks and per month over the last 12
     * months of a daily flow series.
     *
     * @param  array<string, float>  $daily
     * @return array{weekly: float, monthly: float}
     */
    public static function periodAverages(array $daily, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $series = fn (): TimeSeriesQuery => new TimeSeriesQuery($daily, 'sum', $start, $end);

        return [
            'weekly' => (float) ($series()->lastWeeks(52)->get()->avg() ?? 0),
            'monthly' => (float) ($series()->lastMonths(12)->get()->avg() ?? 0),
        ];
    }
}

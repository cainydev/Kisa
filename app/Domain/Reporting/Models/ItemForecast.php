<?php

namespace App\Domain\Reporting\Models;

use App\Domain\Catalog\Models\Item;
use App\Support\Stats\TimeSeriesQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The nightly usage (materials) or sales (finished goods) projection of one
 * item. It never holds stock: depletion is always worked out against the live
 * stock the caller passes in.
 */
class ItemForecast extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'window_start' => 'immutable_date',
            'window_end' => 'immutable_date',
            'generated_at' => 'immutable_datetime',
            'usage_series' => 'array',
            'stock_series' => 'array',
            'total_usage' => 'float',
            'avg_daily_usage' => 'float',
            'avg_weekly_usage' => 'float',
            'avg_monthly_usage' => 'float',
            'forecast_daily_usage' => 'float',
            'depletion_date' => 'immutable_date',
        ];
    }

    /**
     * The forecasts of the given items, keyed by item id.
     *
     * @param  iterable<int>  $itemIds
     * @return Collection<int, self>
     */
    public static function forItems(iterable $itemIds): Collection
    {
        return self::query()->whereIn('item_id', collect($itemIds)->all())->get()->keyBy('item_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Usage (or units sold) per day.
     */
    public function usage(): TimeSeriesQuery
    {
        return new TimeSeriesQuery($this->usage_series ?? [], 'sum', $this->window_start, $this->window_end);
    }

    /**
     * Stock level at the end of each day.
     */
    public function stock(): TimeSeriesQuery
    {
        return new TimeSeriesQuery($this->stock_series ?? [], 'last', $this->window_start, $this->window_end);
    }

    /**
     * Expected usage per month at the forecast rate.
     */
    public function forecastMonthlyUsage(): float
    {
        return $this->forecast_daily_usage * 30;
    }

    /**
     * When the given live stock runs out once $reserved is spoken for: today
     * when the reservation already eats it, never (null) without usage.
     */
    public function depletionDateFor(float $liveStock, float $reserved = 0.0): ?CarbonImmutable
    {
        if ($reserved > 0 && $liveStock - $reserved <= 0) {
            return CarbonImmutable::today();
        }

        return self::depletion($liveStock - $reserved, $this->forecast_daily_usage);
    }

    /**
     * Never (null) without usage, today when nothing is left, otherwise the
     * available stock extrapolated at the daily rate.
     */
    public static function depletion(float $available, float $dailyRate): ?CarbonImmutable
    {
        if ($dailyRate <= 0) {
            return null;
        }

        if ($available <= 0) {
            return CarbonImmutable::today();
        }

        return CarbonImmutable::now()->addSeconds((int) round($available / $dailyRate * 86400));
    }
}

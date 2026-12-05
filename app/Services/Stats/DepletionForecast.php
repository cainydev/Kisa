<?php

namespace App\Services\Stats;

use App\Domain\Catalog\Models\Item;
use App\Domain\Reporting\Models\ItemForecast;
use App\Domain\Stock\Services\StockQuery;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Answers "what runs out within N days" from the nightly usage rates and the
 * live stock: raw materials from stock_balances, finished goods from the
 * variant stock synced from Billbee. Entities without usage never deplete and
 * are left out; the rest come ordered by how soon they run out.
 */
class DepletionForecast
{
    public function __construct(
        private OpenOrderReservations $reservations,
        private StockQuery $stock,
    ) {}

    /**
     * Raw materials and packaging projected to run out on or before
     * `$withinDays` from now. What open, not yet produced orders still need is
     * taken out of the stock first (see OpenOrderReservations). Quantities
     * are in each item's base unit (grams or pieces).
     *
     * @return Collection<int, array{item: Item, stock: float, reserved: float, depletion: CarbonImmutable}>
     */
    public function materials(int $withinDays = 30): Collection
    {
        $deadline = CarbonImmutable::now()->addDays($withinDays);
        $reservations = $this->reservations->perItem();
        $items = Item::query()->stockable()->with('defaultSupplier')->get();
        $stock = $this->stock->onHandByItem($items->modelKeys());
        $forecasts = ItemForecast::forItems($items->modelKeys());

        return $items
            ->map(function (Item $item) use ($reservations, $stock, $forecasts): array {
                $live = $stock->get($item->id)?->total() ?? 0.0;
                $reserved = $reservations->get($item->id)?->grams ?? 0.0;

                return [
                    'item' => $item,
                    'stock' => $live,
                    'reserved' => $reserved,
                    'depletion' => $forecasts->has($item->id)
                        ? $forecasts->get($item->id)->depletionDateFor($live, $reserved)
                        : ($reserved > 0 && $live <= $reserved ? CarbonImmutable::today() : null),
                ];
            })
            ->filter(fn (array $row) => $row['depletion'] !== null && $row['depletion']->lessThanOrEqualTo($deadline))
            ->sortBy('depletion')
            ->values();
    }

    /**
     * Variants projected to run out on or before `$withinDays` from now.
     *
     * @return Collection<int, array{variant: Variant, avgDaily: float, depletion: CarbonImmutable}>
     */
    public function variants(int $withinDays = 30): Collection
    {
        $deadline = CarbonImmutable::now()->addDays($withinDays);

        return Variant::query()->with(['product', 'forecast'])->get()
            ->map(fn (Variant $variant): array => [
                'variant' => $variant,
                'avgDaily' => $variant->forecast?->forecast_daily_usage ?? 0.0,
                'depletion' => $variant->forecast !== null
                    ? ItemForecast::depletion((float) ($variant->stock ?? 0), $variant->forecast->forecast_daily_usage)
                    : null,
            ])
            ->filter(fn (array $row) => $row['depletion'] !== null && $row['depletion']->lessThanOrEqualTo($deadline))
            ->sortBy('depletion')
            ->values();
    }
}

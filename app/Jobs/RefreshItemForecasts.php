<?php

namespace App\Jobs;

use App\Domain\Catalog\Models\Item;
use App\Domain\Reporting\Services\ItemForecastService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Targeted forecast refresh for the items touched by a posted stock document,
 * keeping usage rates, sparklines, and depletion dates current without waiting
 * for the nightly full rebuild.
 */
class RefreshItemForecasts implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 2;

    /**
     * @param  list<int>  $itemIds
     */
    public function __construct(public array $itemIds)
    {
        $this->itemIds = array_values(array_unique(array_map('intval', $itemIds)));
    }

    public function handle(ItemForecastService $forecasts): void
    {
        if ($this->itemIds === []) {
            return;
        }

        $stockableIds = Item::query()
            ->stockable()
            ->whereKey($this->itemIds)
            ->orderBy('id')
            ->pluck('id');

        if ($stockableIds->isEmpty()) {
            return;
        }

        $forecasts->generate($stockableIds);
    }
}

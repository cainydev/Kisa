<?php

namespace App\Jobs;

use App\Domain\Catalog\Models\Item;
use App\Domain\Reporting\Services\ItemForecastService;
use App\Support\Stats\ForecastRegeneration;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Manually triggered rebuild of the raw-material forecasts behind the reorder
 * table — the same work the nightly stats:generate run does for materials.
 */
class RegenerateItemForecasts implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $uniqueFor = 600;

    public int $tries = 1;

    public function handle(ItemForecastService $forecasts): void
    {
        ForecastRegeneration::start(Item::query()->rawMaterials()->count());

        try {
            $forecasts->generate(afterEach: fn () => ForecastRegeneration::advance());
        } finally {
            ForecastRegeneration::finish();
        }
    }

    /**
     * Clear a run that never started, e.g. when the job failed before handle().
     */
    public function failed(?Throwable $exception): void
    {
        ForecastRegeneration::finish();
    }
}

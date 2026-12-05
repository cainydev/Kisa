<?php

namespace App\Jobs;

use App\Domain\Reporting\Services\VariantForecastService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Rebuild the sales forecasts of some or all variants in the background.
 */
class RegenerateVariantForecasts implements ShouldQueue
{
    use Queueable;

    /**
     * Variant ids to regenerate, or null for all. Only ids are stored so the
     * queue payload stays small.
     *
     * @var array<int, int>|null
     */
    private ?array $variantIds;

    public function __construct(Collection|Model|array|null $variants = null)
    {
        $this->variantIds = match (true) {
            $variants === null => null,
            $variants instanceof Model => [$variants->getKey()],
            $variants instanceof Collection => $variants->map(fn ($variant) => $variant instanceof Model ? $variant->getKey() : $variant)->all(),
            default => array_map(fn ($variant) => $variant instanceof Model ? $variant->getKey() : $variant, $variants),
        };
    }

    public function handle(VariantForecastService $forecasts): void
    {
        $time = microtime(true);

        $count = $forecasts->generate($this->variantIds);

        Log::info("Variant forecasts: {$count} regenerated in ".round(microtime(true) - $time, 2).' seconds');
    }
}

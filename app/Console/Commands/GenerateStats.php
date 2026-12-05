<?php

namespace App\Console\Commands;

use App\Domain\Reporting\Services\ItemForecastService;
use App\Domain\Reporting\Services\VariantForecastService;
use Illuminate\Console\Command;

/**
 * Nightly rebuild of the usage and sales forecasts in item_forecasts.
 */
class GenerateStats extends Command
{
    protected $signature = 'stats:generate {entity? : materials or variants; both when omitted}';

    protected $description = 'Regenerate the item forecasts (raw-material usage and finished-good sales)';

    public function handle(ItemForecastService $materials, VariantForecastService $variants): int
    {
        $entity = $this->argument('entity');

        if (! in_array($entity, [null, 'materials', 'variants'], true)) {
            $this->error("Unknown entity: {$entity}. Use materials or variants.");

            return self::FAILURE;
        }

        if ($entity !== 'variants') {
            $this->components->task('Raw-material forecasts', fn () => $materials->generate());
        }

        if ($entity !== 'materials') {
            $this->components->task('Finished-good forecasts', fn () => $variants->generate());
        }

        return self::SUCCESS;
    }
}

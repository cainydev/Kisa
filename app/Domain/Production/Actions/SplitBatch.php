<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Move some outputs of a draft batch into a new draft batch of their own, so
 * they are mixed (and numbered) separately.
 */
class SplitBatch
{
    /**
     * @param  list<int>  $outputIds
     */
    public function execute(ProductionBatch $batch, array $outputIds): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $outputIds): ProductionBatch {
            $batch = ProductionBatch::query()->whereKey($batch->id)->lockForUpdate()->with('outputs')->firstOrFail();

            if ($batch->status !== BatchStatus::Draft) {
                throw new DomainException('Nur ein Entwurf kann aufgeteilt werden.');
            }

            $outputIds = array_values(array_unique($outputIds));
            $own = $batch->outputs->pluck('id');

            if ($outputIds === [] || array_diff($outputIds, $own->all()) !== [] || count($outputIds) >= $own->count()) {
                throw new DomainException('Zum Aufteilen muss ein Teil der Positionen gewählt werden, aber nicht alle.');
            }

            $split = ProductionBatch::create([
                'bottle_id' => $batch->bottle_id,
                'product_id' => $batch->product_id,
                'recipe_version_id' => $batch->recipe_version_id,
                'status' => BatchStatus::Draft,
            ]);

            $batch->outputs->whereIn('id', $outputIds)->each->update(['production_batch_id' => $split->id]);

            return $split->load('outputs.variant');
        });
    }
}

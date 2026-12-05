<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Confirm a draft batch: its outputs are settled and the product's recipe in
 * force now is frozen onto it.
 */
class ConfirmBatch
{
    public function execute(ProductionBatch $batch): ProductionBatch
    {
        return DB::transaction(function () use ($batch): ProductionBatch {
            $batch = ProductionBatch::query()->whereKey($batch->id)->lockForUpdate()->with('product')->firstOrFail();

            if ($batch->status !== BatchStatus::Draft) {
                throw new DomainException('Nur ein Entwurf kann bestätigt werden.');
            }

            if (! $batch->outputs()->exists()) {
                throw new DomainException('Der Ansatz hat keine Positionen.');
            }

            $recipeVersionId = $batch->product->activeRecipeVersion()->value('recipe_versions.id');

            if ($recipeVersionId === null) {
                throw new DomainException("Für {$batch->product->name} ist kein Rezept hinterlegt.");
            }

            $batch->update(['status' => BatchStatus::Confirmed, 'recipe_version_id' => $recipeVersionId]);

            return $batch->fresh(['outputs', 'recipeVersion.lines']);
        });
    }
}

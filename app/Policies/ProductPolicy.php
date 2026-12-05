<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A product can be deleted only before it has a published recipe, variants
 * or production batches.
 */
class ProductPolicy extends RecordPolicy
{
    /**
     * @param  Product  $record
     */
    public function delete(User $user, Model $record): bool
    {
        return ! $record->recipeVersions()->exists()
            && ! $record->variants()->exists()
            && ! $record->productionBatches()->exists();
    }
}

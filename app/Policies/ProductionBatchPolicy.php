<?php

namespace App\Policies;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A batch can be changed until it is posted, and deleted only as a draft:
 * posted and reversed batches are production history.
 */
class ProductionBatchPolicy extends RecordPolicy
{
    /**
     * @param  ProductionBatch  $record
     */
    public function update(User $user, Model $record): bool
    {
        return $record->status->isMutable();
    }

    /**
     * @param  ProductionBatch  $record
     */
    public function delete(User $user, Model $record): bool
    {
        return $record->status === BatchStatus::Draft;
    }
}

<?php

namespace App\Policies;

use App\Domain\Production\Enums\BatchStatus;
use App\Models\Bottle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A production run can be deleted only while all of its batches are drafts
 * or cancelled; a run with posted or reversed batches is history.
 */
class BottlePolicy extends RecordPolicy
{
    /**
     * @param  Bottle  $record
     */
    public function delete(User $user, Model $record): bool
    {
        return ! $record->batches()
            ->whereNotIn('status', [BatchStatus::Draft->value, BatchStatus::Cancelled->value])
            ->exists();
    }
}

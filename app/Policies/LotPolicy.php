<?php

namespace App\Policies;

use App\Domain\Stock\Models\Lot;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Lots are traceability anchors and are never deleted.
 */
class LotPolicy extends RecordPolicy
{
    /**
     * @param  Lot  $record
     */
    public function delete(User $user, Model $record): bool
    {
        return false;
    }
}

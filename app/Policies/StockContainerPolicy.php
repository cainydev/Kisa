<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Containers are received through a delivery and never deleted: they are
 * closed or discarded through the ledger instead.
 */
class StockContainerPolicy extends RecordPolicy
{
    public function delete(User $user, Model $record): bool
    {
        return false;
    }
}

<?php

namespace App\Policies;

use App\Models\Delivery;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A delivery can be deleted only while it has no received containers; once
 * containers have been booked into the ledger, the delivery and its frozen
 * certificate snapshot must remain for audit traceability.
 */
class DeliveryPolicy extends RecordPolicy
{
    /**
     * @param  Delivery  $record
     */
    public function delete(User $user, Model $record): bool
    {
        return ! $record->containers()->exists();
    }
}

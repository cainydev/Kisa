<?php

namespace App\Policies;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * An item can be deleted only while nothing refers to it: no ledger entry,
 * recipe line, packaging line, lot, container or variant.
 */
class ItemPolicy extends RecordPolicy
{
    /**
     * @param  Item  $record
     */
    public function delete(User $user, Model $record): bool
    {
        return ! $record->recipeLines()->exists()
            && ! $record->variant()->exists()
            && ! $record->packagingLines()->exists()
            && ! Lot::query()->where('item_id', $record->id)->exists()
            && ! StockContainer::query()->where('item_id', $record->id)->exists()
            && ! StockLedgerEntry::query()->where('item_id', $record->id)->exists();
    }
}

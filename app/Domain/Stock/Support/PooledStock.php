<?php

namespace App\Domain\Stock\Support;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockLocation;
use DomainException;

/**
 * Helpers for pooled items (packaging and other consumables): stocked in the
 * ledger as one balance per location, without lots or containers.
 */
final class PooledStock
{
    /**
     * @throws DomainException when the item is not stocked as a pooled ledger balance
     */
    public static function assertPooled(Item $item): void
    {
        if (! $item->isPooled()) {
            throw new DomainException("„{$item->displayName()}“ wird nicht als Sammelbestand geführt, sondern pro Charge und Gebinde.");
        }
    }

    /**
     * The pooled balance of an item at one location, in thousandths. Pass
     * $lock inside a transaction to hold the row until it commits.
     */
    public static function onHand(Item $item, LocationCode $location = LocationCode::Warehouse, bool $lock = false): int
    {
        $balance = StockBalance::query()
            ->where('balance_key', StockBalance::makeKey(StockLocation::byCode($location)->id, $item->id, null, null))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        return $balance === null ? 0 : Thousandths::parse($balance->getRawOriginal('quantity_on_hand'));
    }
}

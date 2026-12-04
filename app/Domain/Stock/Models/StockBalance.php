<?php

namespace App\Domain\Stock\Models;

use App\Domain\Catalog\Models\Item;
use App\Models\Bag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * The materialised on-hand quantity of one item/lot/container at one internal
 * location: always the sum of its ledger entries, never negative.
 */
class StockBalance extends Model
{
    public const CREATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'decimal:3',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new LogicException('Stock balances cannot be deleted.');
        });
    }

    /**
     * The unique key of a balance. Nullable lot/container become 0 so the key is
     * unique and sorts the same on MariaDB and SQLite, which both treat NULLs
     * in a composite unique index as distinct.
     */
    public static function makeKey(int $locationId, int $itemId, ?int $lotId, ?int $bagId): string
    {
        return "{$locationId}:{$itemId}:".($lotId ?? 0).':'.($bagId ?? 0);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    public function bag(): BelongsTo
    {
        return $this->belongsTo(Bag::class)->withTrashed();
    }
}

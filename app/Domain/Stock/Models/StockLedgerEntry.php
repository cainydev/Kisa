<?php

namespace App\Domain\Stock\Models;

use App\Domain\Catalog\Models\Item;
use App\Models\Bag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One side of a movement: a signed quantity (in the item's base unit) into
 * (+) or out of (−) a location. Append-only.
 */
class StockLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Stock ledger entries are immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Stock ledger entries are immutable.');
        });
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'stock_document_id');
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

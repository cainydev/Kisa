<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Models\Herb;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The permanent master-data identity of anything KISA stocks, consumes or
 * sells. During the transition each legacy raw-material row (herbs) and each
 * finished-good row (variants) owns exactly one Item.
 */
class Item extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'type' => ItemType::class,
            'base_unit' => UnitOfMeasure::class,
            'stock_source' => StockSource::class,
            'is_lot_tracked' => 'boolean',
            'is_container_tracked' => 'boolean',
        ];
    }

    /**
     * A raw material: weighed in grams, stocked in our ledger, tracked per lot
     * and per container.
     */
    public static function createRawMaterial(): self
    {
        return self::create([
            'type' => ItemType::RawMaterial,
            'base_unit' => UnitOfMeasure::Gram,
            'stock_source' => StockSource::Ledger,
            'is_lot_tracked' => true,
            'is_container_tracked' => true,
        ]);
    }

    /**
     * A finished good: counted in pieces, its stock owned by the external
     * sales system.
     */
    public static function createFinishedGood(): self
    {
        return self::create([
            'type' => ItemType::FinishedGood,
            'base_unit' => UnitOfMeasure::Piece,
            'stock_source' => StockSource::External,
            'is_lot_tracked' => false,
            'is_container_tracked' => false,
        ]);
    }

    /**
     * The legacy raw-material row bridged to this item.
     */
    public function herb(): HasOne
    {
        return $this->hasOne(Herb::class);
    }

    /**
     * The legacy finished-good row bridged to this item.
     */
    public function variant(): HasOne
    {
        return $this->hasOne(Variant::class);
    }
}

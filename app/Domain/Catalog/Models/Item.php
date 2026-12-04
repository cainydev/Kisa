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
 * sells. Herbs and variants each own exactly one Item.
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
     * A raw herb: weighed in grams, stocked in our ledger, tracked per lot and sack.
     */
    public static function createForHerb(): self
    {
        return self::create([
            'type' => ItemType::Herb,
            'base_unit' => UnitOfMeasure::Gram,
            'stock_source' => StockSource::Ledger,
            'is_lot_tracked' => true,
            'is_container_tracked' => true,
        ]);
    }

    /**
     * A sellable variant: counted in pieces, stock owned by Billbee.
     */
    public static function createForVariant(): self
    {
        return self::create([
            'type' => ItemType::Variant,
            'base_unit' => UnitOfMeasure::Piece,
            'stock_source' => StockSource::External,
            'is_lot_tracked' => false,
            'is_container_tracked' => false,
        ]);
    }

    public function herb(): HasOne
    {
        return $this->hasOne(Herb::class);
    }

    public function variant(): HasOne
    {
        return $this->hasOne(Variant::class);
    }
}

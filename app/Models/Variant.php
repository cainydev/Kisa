<?php

namespace App\Models;

use App\Domain\Catalog\DTOs\StockSnapshot;
use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Jobs\SyncVariantFromBillbee;
use App\Support\Stats\VariantStats;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Variant extends Model
{
    protected $guarded = [];

    /**
     * Always queries the related product
     *
     * @var string[]
     */
    protected $with = ['product'];

    protected function casts(): array
    {
        return [
            'stats' => VariantStats::class,
            'stock_synced_at' => 'immutable_datetime',
        ];
    }

    /**
     * Every variant owns a catalog Item. One that can be matched to Billbee
     * fetches its Billbee data in the background once it is saved; creating a
     * variant never waits on Billbee.
     */
    public static function booted(): void
    {
        static::creating(function (Variant $variant): void {
            if ($variant->item_id === null) {
                $variant->item_id = Item::createFinishedGood()->id;
            }
        });

        static::created(function (Variant $variant): void {
            if (filled($variant->sku) || filled($variant->billbee_id)) {
                SyncVariantFromBillbee::dispatch($variant->id)->afterCommit();
            }
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * The variant's stock as last synced from Billbee, which owns it.
     */
    public function stockSnapshot(): StockSnapshot
    {
        return new StockSnapshot(
            (float) ($this->stock ?? 0),
            UnitOfMeasure::Piece,
            StockSource::External,
            $this->stock_synced_at,
        );
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function bottles(): BelongsToMany
    {
        return $this->belongsToMany(Bottle::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(BottlePosition::class);
    }

    public function orderPositions(): HasMany
    {
        return $this->hasMany(OrderPosition::class);
    }

    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'order_positions');
    }

    public function labels(): MorphMany
    {
        return $this->morphMany(Label::class, 'labelable');
    }

    public function herbsNeededFor(int $amount): iterable
    {
        return $this->product
            ->recipeIngredients
            ->pluck('percentage', 'herb_id')
            ->map(fn ($percentage) => $this->size * ($percentage / 100.0) * $amount);
    }

    public function name(): Attribute
    {
        return new Attribute(get: fn () => "{$this->product->name} {$this->size}g");
    }
}

<?php

namespace App\Models;

use App\Domain\Catalog\DTOs\StockSnapshot;
use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Domain\Catalog\Models\VariantPackagingLine;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Reporting\Models\ItemForecast;
use App\Jobs\SyncVariantFromBillbee;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;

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
                $product = Product::query()->find($variant->product_id);
                $variant->item_id = Item::createFinishedGood(trim(($product?->name ?? 'Variante')." {$variant->size} g"))->id;
            }
        });

        static::updated(function (Variant $variant): void {
            if ($variant->wasChanged(['size', 'product_id'])) {
                $variant->item?->update(['name' => trim(($variant->product?->name ?? 'Variante')." {$variant->size} g")]);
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
     * The nightly sales projection of this variant's item.
     */
    public function forecast(): HasOne
    {
        return $this->hasOne(ItemForecast::class, 'item_id', 'item_id');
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

    /**
     * Every batch output producing this variant.
     */
    public function batchOutputs(): HasMany
    {
        return $this->hasMany(BatchOutput::class);
    }

    /**
     * The packaging one produced unit consumes (pouch, label, ...).
     */
    public function packagingLines(): HasMany
    {
        return $this->hasMany(VariantPackagingLine::class);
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

    /**
     * Grams of each material (item id => grams) the given units need under
     * the recipe in force.
     *
     * @return Collection<int, float>
     */
    public function materialsNeededFor(int $amount): Collection
    {
        return ($this->product?->activeRecipeVersion?->lines ?? collect())
            ->mapWithKeys(fn ($line): array => [$line->item_id => $this->size * ((float) $line->percentage / 100.0) * $amount]);
    }

    public function name(): Attribute
    {
        return new Attribute(get: fn () => "{$this->product->name} {$this->size}g");
    }
}

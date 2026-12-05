<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Models\Supplier;
use App\Models\Variant;
use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

/**
 * The catalog master of anything KISA stocks, consumes or sells: a raw
 * material (weighed, stocked in our ledger, tracked per lot and container),
 * packaging (counted, stocked in our ledger as one pooled balance) or a
 * finished good (counted, its stock owned by the sales system and
 * represented by a variant).
 */
class Item extends Model
{
    /** @use HasFactory<ItemFactory> */
    use HasFactory;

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

    protected static function newFactory(): ItemFactory
    {
        return ItemFactory::new();
    }

    /**
     * A raw material: weighed in grams, stocked in our ledger, tracked per lot
     * and per container.
     */
    public static function createRawMaterial(string $name, ?string $fullName = null, ?int $defaultSupplierId = null): self
    {
        return self::create([
            'name' => $name,
            'full_name' => $fullName,
            'default_supplier_id' => $defaultSupplierId,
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
    public static function createFinishedGood(string $name): self
    {
        return self::create([
            'name' => $name,
            'type' => ItemType::FinishedGood,
            'base_unit' => UnitOfMeasure::Piece,
            'stock_source' => StockSource::External,
            'is_lot_tracked' => false,
            'is_container_tracked' => false,
        ]);
    }

    /**
     * Packaging or another consumable: counted in pieces, stocked in our
     * ledger as one pooled balance without lots or containers.
     */
    public static function createPackaging(string $name, ?string $fullName = null, ?int $defaultSupplierId = null): self
    {
        return self::create([
            'name' => $name,
            'full_name' => $fullName,
            'default_supplier_id' => $defaultSupplierId,
            'type' => ItemType::Packaging,
            'base_unit' => UnitOfMeasure::Piece,
            'stock_source' => StockSource::Ledger,
            'is_lot_tracked' => false,
            'is_container_tracked' => false,
        ]);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeRawMaterials(Builder $query): void
    {
        $query->where('type', ItemType::RawMaterial->value);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePackaging(Builder $query): void
    {
        $query->where('type', ItemType::Packaging->value);
    }

    /**
     * Everything our own ledger stocks and production consumes: raw
     * materials and packaging.
     *
     * @param  Builder<self>  $query
     */
    public function scopeStockable(Builder $query): void
    {
        $query->whereIn('type', [ItemType::RawMaterial->value, ItemType::Packaging->value]);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeFinishedGoods(Builder $query): void
    {
        $query->where('type', ItemType::FinishedGood->value);
    }

    /**
     * Names for the given items in one query.
     *
     * @param  iterable<int>  $ids
     * @return Collection<int, string> item id => name
     */
    public static function namesFor(iterable $ids): Collection
    {
        $ids = collect($ids)->all();

        if ($ids === []) {
            return collect();
        }

        return self::query()->whereKey($ids)->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, $id): array => [(int) $id => $name]);
    }

    public function displayName(): string
    {
        return $this->name ?? "#{$this->id}";
    }

    public function isRawMaterial(): bool
    {
        return $this->type === ItemType::RawMaterial;
    }

    public function isPackaging(): bool
    {
        return $this->type === ItemType::Packaging;
    }

    /**
     * Stocked in our ledger as one balance per location, without lots or
     * containers (packaging and other consumables).
     */
    public function isPooled(): bool
    {
        return $this->stock_source === StockSource::Ledger && ! $this->is_lot_tracked && ! $this->is_container_tracked;
    }

    /**
     * A quantity in this item's base unit, e.g. "1.250 g" or "300 Stk.".
     */
    public function formatQuantity(int|float $quantity, bool $signed = false): string
    {
        return ($this->base_unit ?? UnitOfMeasure::Gram)->format($quantity, $signed);
    }

    public function defaultSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'default_supplier_id');
    }

    /**
     * Every recipe line using this material, across all versions.
     */
    public function recipeLines(): HasMany
    {
        return $this->hasMany(RecipeLine::class);
    }

    /**
     * Every variant packaging line consuming this packaging item.
     */
    public function packagingLines(): HasMany
    {
        return $this->hasMany(VariantPackagingLine::class);
    }

    /**
     * The variant this finished good is sold as.
     */
    public function variant(): HasOne
    {
        return $this->hasOne(Variant::class);
    }
}

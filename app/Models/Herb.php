<?php

namespace App\Models;

use App\Domain\Catalog\Models\Item;
use App\Support\Stats\HerbStats;
use App\Traits\CachedAttributes;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Herb extends Model
{
    use CachedAttributes, HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'stats' => HerbStats::class,
        ];
    }

    /**
     * Every herb owns a catalog Item; give new herbs theirs on creation.
     */
    protected static function booted(): void
    {
        static::creating(function (self $herb): void {
            if ($herb->item_id === null) {
                $herb->item_id = Item::createRawMaterial()->id;
            }
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function toSearchableArray(): array
    {
        $prods = $this->products->pluck('name')->implode(', ');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'fullname' => $this->fullname,
            'prods' => $prods,
        ];
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class);
    }

    public function bags(): HasMany
    {
        return $this->hasMany(Bag::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    protected function currentStock(): Attribute
    {
        return Attribute::make(get: fn () => HerbStats::for($this)->currentStock());
    }
}

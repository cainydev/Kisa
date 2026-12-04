<?php

namespace App\Domain\Catalog\Models;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * An immutable, numbered revision of a product's recipe. The only change a
 * version ever accepts is being superseded, once, by its successor.
 */
class RecipeVersion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'valid_from' => 'immutable_datetime',
            'superseded_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new LogicException('Recipe versions are immutable and cannot be deleted.');
        });

        static::updating(function (self $version): void {
            $changed = array_diff(array_keys($version->getDirty()), ['superseded_at', 'updated_at']);

            if ($changed !== []) {
                throw new LogicException('Recipe versions are immutable; only superseded_at may be set.');
            }

            if ($version->getOriginal('superseded_at') !== null) {
                throw new LogicException('A superseded recipe version cannot be changed again.');
            }
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RecipeLine::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

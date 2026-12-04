<?php

namespace App\Domain\Catalog\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One ingredient share of a recipe version. Written once, never changed.
 */
class RecipeLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'percentage' => 'decimal:3',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Recipe lines are immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Recipe lines are immutable.');
        });
    }

    public function recipeVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}

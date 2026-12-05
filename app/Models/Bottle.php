<?php

namespace App\Models;

use App\Domain\Production\Models\ProductionBatch;
use App\Traits\CachedAttributes;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

use function str;

/**
 * Represents a bottling process.
 * Has many positions and is fulfilled by a user.
 */
class Bottle extends Model
{
    use CachedAttributes, HasFactory;

    protected $casts = [
        'date' => 'datetime:d.m.Y',
    ];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::created(function (self $bottle) {
            $bottle->description = $bottle->generateDescription();
        });

        static::updated(function (self $bottle) {
            $bottle->description = $bottle->generateDescription();
        });
    }

    public function generateDescription(): string
    {
        return $this
            ->positions()
            ->with(['variant.product', 'variant.product.type'])
            ->get()
            ->map(function ($pos) {
                $name = str($pos->variant->product->name);
                if ($name->startsWith('Nr.')) {
                    return $name->take(6);
                } elseif ($name->startsWith('Bio ')) {
                    return $name->after('Bio ')->limit(12, '.');
                } else {
                    return $name->limit(12, '.');
                }
            })
            ->unique()
            ->sort()
            ->join(', ');
    }

    /**
     * The bottle positions
     */
    public function positions(): HasMany
    {
        return $this->hasMany(BottlePosition::class);
    }

    public function description(): Attribute
    {
        return $this->cachedAttribute(
            key: 'description',
            default: fn () => $this->generateDescription(),
            cacheDuration: 60 * 60 * 24 * 31, // 31 days
            saveOnMiss: true
        )();
    }

    /**
     * The production batches mixed in this run.
     */
    public function batches(): HasMany
    {
        return $this->hasMany(ProductionBatch::class);
    }

    /**
     * The user fulfilling the bottle
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Calculates if all positions are finished
     */
    public function finished(): bool
    {
        return $this->positions->every(fn (BottlePosition $pos): bool => (bool) $pos->uploaded);
    }
}

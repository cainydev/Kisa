<?php

namespace App\Domain\Catalog\Models;

use App\Models\Variant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One packaging item a variant consumes per produced unit, e.g. one pouch
 * and two labels. Quantities are in the packaging item's base unit.
 */
class VariantPackagingLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity_per_unit' => 'decimal:3',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}

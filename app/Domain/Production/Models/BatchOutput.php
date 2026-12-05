<?php

namespace App\Domain\Production\Models;

use App\Domain\Catalog\Models\Item;
use App\Models\BottlePosition;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Units of one finished good a batch produces, with the fill weight per unit
 * frozen at batch creation.
 */
class BatchOutput extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_fill_weight' => 'decimal:3',
            'uploaded_to_external' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (self $output): void {
            if (self::batchIsFinalized($output->getRawOriginal('production_batch_id'))) {
                throw new LogicException('Outputs of a posted or reversed batch cannot be deleted.');
            }
        });

        static::updating(function (self $output): void {
            $changed = array_diff(array_keys($output->getDirty()), ['uploaded_to_external', 'updated_at']);

            if ($changed !== [] && self::batchIsFinalized($output->getRawOriginal('production_batch_id'))) {
                throw new LogicException('Outputs of a posted or reversed batch can only be marked as uploaded.');
            }
        });
    }

    private static function batchIsFinalized(?int $batchId): bool
    {
        return (bool) ProductionBatch::query()->whereKey($batchId)->first(['id', 'status'])?->status->isFinalized();
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'production_batch_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }

    public function legacyPosition(): BelongsTo
    {
        return $this->belongsTo(BottlePosition::class, 'legacy_bottle_position_id');
    }
}

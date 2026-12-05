<?php

namespace App\Domain\Production\Models;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockContainer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One container drawn for a batch: the planned and the actually weighed
 * quantity of a material from one lot.
 */
class BatchAllocation extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'planned_quantity' => 'decimal:3',
            'actual_quantity' => 'decimal:3',
        ];
    }

    protected static function booted(): void
    {
        $guard = function (self $allocation): void {
            $batch = ProductionBatch::query()->whereKey($allocation->getRawOriginal('production_batch_id'))->first(['id', 'status']);

            if ($batch?->status->isFinalized()) {
                throw new LogicException('Allocations of a posted or reversed batch are immutable.');
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }

    /**
     * Unique per container within a batch; a material may still be split over
     * any number of containers and lots.
     */
    public static function makeKey(int $batchId, int $itemId, int $lotId, ?int $containerId): string
    {
        return "{$batchId}:{$itemId}:{$lotId}:".($containerId ?? 0);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductionBatch::class, 'production_batch_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(StockContainer::class);
    }
}

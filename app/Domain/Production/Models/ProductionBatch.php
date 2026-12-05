<?php

namespace App\Domain\Production\Models;

use App\Domain\Catalog\Models\RecipeLine;
use App\Domain\Catalog\Models\RecipeVersion;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Bottle;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One mix of one product within a production run: its outputs (units per
 * variant), the containers it draws from, and — once posted — its
 * consumption document and printed lot number.
 */
class ProductionBatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => BatchStatus::class,
            'is_generated_lot_number' => 'boolean',
            'printed_number_unverified' => 'boolean',
            'posted_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        $describeRun = fn (self $batch) => Bottle::query()->find($batch->bottle_id)?->refreshDescription();

        static::created($describeRun);
        static::deleted($describeRun);

        static::deleting(function (self $batch): void {
            if ($batch->status->isFinalized()) {
                throw new LogicException('A posted or reversed production batch cannot be deleted.');
            }
        });

        static::updating(function (self $batch): void {
            $original = BatchStatus::from($batch->getRawOriginal('status'));

            if (in_array($original, [BatchStatus::Reversed, BatchStatus::Cancelled], true)) {
                throw new LogicException("A {$original->value} production batch cannot be changed.");
            }

            if ($original === BatchStatus::Posted) {
                $changed = array_diff(array_keys($batch->getDirty()), ['status', 'reversal_document_id', 'updated_at']);

                if ($changed !== [] || ($batch->isDirty('status') && $batch->status !== BatchStatus::Reversed)) {
                    throw new LogicException('A posted production batch can only be reversed.');
                }
            }
        });
    }

    /**
     * Total fill weight of all outputs, in thousandths of the base unit.
     */
    public function totalFillWeightThousandths(): int
    {
        return $this->outputs->sum(
            fn (BatchOutput $output): int => $output->quantity * Thousandths::parse($output->getRawOriginal('unit_fill_weight'))
        );
    }

    /**
     * What the recipe asks for, per material item, in thousandths.
     *
     * @return array<int, int>
     */
    public function requiredMaterials(): array
    {
        if ($this->recipeVersion === null) {
            return [];
        }

        $total = $this->totalFillWeightThousandths();

        return $this->recipeVersion->lines
            ->mapWithKeys(fn (RecipeLine $line): array => [
                $line->item_id => intdiv($total * Thousandths::parse($line->getRawOriginal('percentage')) + 50_000, 100_000),
            ])
            ->all();
    }

    /**
     * What is allocated (actually weighed), per material item, in thousandths.
     *
     * @return array<int, int>
     */
    public function allocatedMaterials(): array
    {
        return $this->allocations
            ->groupBy('item_id')
            ->map(fn ($allocations): int => $allocations->sum(
                fn (BatchAllocation $allocation): int => Thousandths::parse($allocation->getRawOriginal('actual_quantity'))
            ))
            ->all();
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function recipeVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class);
    }

    public function provenanceLot(): BelongsTo
    {
        return $this->belongsTo(Lot::class, 'provenance_lot_id');
    }

    public function consumptionDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'consumption_document_id');
    }

    public function reversalDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'reversal_document_id');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(BatchOutput::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(BatchAllocation::class);
    }
}

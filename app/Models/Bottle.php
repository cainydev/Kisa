<?php

namespace App\Models;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A production run (Abfüllung): the batches mixed and filled on one date by
 * one operator.
 */
class Bottle extends Model
{
    use HasFactory;

    protected $casts = [
        'date' => 'datetime:d.m.Y',
    ];

    protected $guarded = [];

    /**
     * A short list of the products in the run, e.g. "Blend A, Product B".
     */
    public function generateDescription(): string
    {
        return $this->batches()
            ->with('product')
            ->get()
            ->map(fn (ProductionBatch $batch): string => Str::limit((string) $batch->product?->name, 14, '.'))
            ->filter()
            ->unique()
            ->sort()
            ->join(', ');
    }

    /**
     * The stored description, or, for runs that never stored one, the
     * distinct product names of its batches. Uses loaded batches when present.
     */
    public function displayDescription(): ?string
    {
        if (filled($this->description)) {
            return $this->description;
        }

        $this->loadMissing('batches.product');

        $names = $this->batches->pluck('product.name')->filter()->unique()->sort()->implode(', ');

        return $names !== '' ? $names : null;
    }

    /**
     * Refresh the stored description after the run's batches changed.
     */
    public function refreshDescription(): void
    {
        $this->forceFill(['description' => $this->generateDescription()])->saveQuietly();
    }

    /**
     * The production batches mixed in this run.
     */
    public function batches(): HasMany
    {
        return $this->hasMany(ProductionBatch::class);
    }

    /**
     * The user fulfilling the run.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Finished once every batch is posted (or cancelled) and every posted
     * output reached the sales system. A run without batches is finished.
     */
    public function finished(): bool
    {
        $this->loadMissing('batches.outputs');

        return $this->batches->every(fn (ProductionBatch $batch): bool => $batch->status === BatchStatus::Cancelled
            || $batch->status === BatchStatus::Reversed
            || ($batch->status === BatchStatus::Posted && $batch->outputs->every(fn (BatchOutput $output): bool => $output->uploaded_to_external)));
    }
}

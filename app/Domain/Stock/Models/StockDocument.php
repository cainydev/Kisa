<?php

namespace App\Domain\Stock\Models;

use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * A posted stock movement (Beleg). Immutable: a mistake is corrected by a
 * reversal document, never by editing or deleting.
 */
class StockDocument extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'type' => StockDocumentType::class,
            'reason' => StockMovementReason::class,
            'actor_source' => ActorSource::class,
            'occurred_at' => 'immutable_datetime',
            'posted_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Stock documents are immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Stock documents are immutable.');
        });
    }

    public function entries(): HasMany
    {
        return $this->hasMany(StockLedgerEntry::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * The document this one reverses, when it is a reversal.
     */
    public function reversedDocument(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_document_id');
    }

    /**
     * The reversal of this document, if it was reversed.
     */
    public function reversalDocument(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_document_id');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'reference_type', 'reference_id');
    }
}

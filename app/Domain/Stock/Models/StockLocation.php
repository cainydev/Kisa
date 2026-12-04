<?php

namespace App\Domain\Stock\Models;

use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LocationType;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A place stock can be in. The six canonical locations are seeded by
 * migration and never removed.
 */
class StockLocation extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'code' => LocationCode::class,
            'type' => LocationType::class,
            'allow_negative' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new LogicException('Stock locations cannot be deleted.');
        });
    }

    /**
     * Looked up per call, never memoised: a static cache would outlive the
     * request under Octane and survive database refreshes in tests.
     */
    public static function byCode(LocationCode $code): self
    {
        return self::query()->where('code', $code->value)->firstOrFail();
    }

    public function isInternal(): bool
    {
        return $this->type === LocationType::Internal;
    }
}

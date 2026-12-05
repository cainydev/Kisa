<?php

namespace App\Domain\Stock\Models;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Models\Delivery;
use Carbon\CarbonImmutable;
use Database\Factories\StockContainerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One physical container (Gebinde) of a supplier lot: received with an
 * initial quantity, drawn from and written off only through the stock
 * ledger, and never deleted — it is closed instead. Its live stock is in
 * stock_balances; StockQuery reads it.
 *
 * @property array<string, mixed>|null $metadata free-form facts such as the steaming date
 */
class StockContainer extends Model
{
    /** @use HasFactory<StockContainerFactory> */
    use HasFactory;

    protected $table = 'stock_containers';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'bio' => 'boolean',
            'bestbefore' => 'date:Y-m-d',
            'initial_quantity' => 'decimal:3',
            'status' => ContainerStatus::class,
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $container): void {
            if ($container->item_id === null && $container->lot_id !== null) {
                $container->item_id = Lot::query()->whereKey($container->lot_id)->value('item_id');
            }

            $container->status ??= ContainerStatus::Open;
        });

        static::deleting(function (): never {
            throw new LogicException('Stock containers are never deleted; close them through the ledger instead.');
        });
    }

    protected static function newFactory(): StockContainerFactory
    {
        return StockContainerFactory::new();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', ContainerStatus::Open->value);
    }

    public function isOpen(): bool
    {
        return $this->status === ContainerStatus::Open;
    }

    /**
     * The last steam treatment, kept in the metadata. Clearing it drops the
     * key, and an empty metadata array is stored as null.
     */
    protected function steamed(): Attribute
    {
        return Attribute::make(
            get: fn (): ?CarbonImmutable => filled($this->metadata['steamed'] ?? null)
                ? CarbonImmutable::parse($this->metadata['steamed'])
                : null,
            set: function ($value): array {
                $metadata = $this->metadata ?? [];
                unset($metadata['steamed']);

                if ($value !== null && $value !== '') {
                    $metadata['steamed'] = CarbonImmutable::parse($value)->toDateString();
                }

                return ['metadata' => $metadata === [] ? null : json_encode($metadata)];
            },
        );
    }

    public function initialGrams(): float
    {
        return (float) $this->initial_quantity;
    }

    /**
     * "Material A · Charge 5858".
     */
    public function label(): string
    {
        return ($this->item?->name ?? 'Gebinde')." · Charge {$this->charge}";
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /**
     * Materialised stock per location. Read-only: balances change only
     * through the InventoryLedger.
     */
    public function stockBalances(): HasMany
    {
        return $this->hasMany(StockBalance::class, 'container_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(StockLedgerEntry::class, 'container_id');
    }
}

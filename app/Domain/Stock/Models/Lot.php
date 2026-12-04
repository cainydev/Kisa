<?php

namespace App\Domain\Stock\Models;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Enums\LotStatus;
use App\Models\Bag;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * A supplier's batch of one item, identified by (item, supplier, supplier lot
 * number). One lot may arrive in several deliveries and many containers; each container
 * keeps its own best-before date.
 */
class Lot extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => LotStatus::class,
            'is_organic' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new LogicException('Lots cannot be deleted.');
        });
    }

    /**
     * Find or create the lot for a supplier lot number. The number is trimmed
     * and matched case-insensitively, mirroring MariaDB's unique index
     * collation so tests on SQLite resolve the same lot production would.
     *
     * Two requests may race to create the same new lot; the loser hits the
     * unique index and returns the winner's row. That lookup is a locking
     * read so it sees the committed row even inside a REPEATABLE READ
     * transaction.
     */
    public static function resolveFor(
        int $itemId,
        int $supplierId,
        string $supplierLotNumber,
        bool $isOrganic = true,
        LotStatus $defaultStatus = LotStatus::Unrestricted,
    ): self {
        $number = trim($supplierLotNumber);

        $existing = fn (): Builder => self::query()
            ->where('item_id', $itemId)
            ->where('supplier_id', $supplierId)
            ->whereRaw('LOWER(supplier_lot_number) = ?', [mb_strtolower($number)]);

        $lot = $existing()->first();

        if ($lot !== null) {
            return $lot;
        }

        try {
            return self::create([
                'item_id' => $itemId,
                'supplier_id' => $supplierId,
                'supplier_lot_number' => $number,
                'status' => $defaultStatus,
                'is_organic' => $isOrganic,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $existing()->lockForUpdate()->firstOrFail();
        }
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Every container of this lot, discarded ones included: a physical container
     * never drops out of a lot's traceability.
     */
    public function bags(): HasMany
    {
        return $this->hasMany(Bag::class)->withTrashed();
    }

    /**
     * This lot's materialised stock per location. Read-only: balances
     * change only through the InventoryLedger.
     */
    public function stockBalances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    /**
     * Every ledger movement of this lot.
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(StockLedgerEntry::class);
    }
}

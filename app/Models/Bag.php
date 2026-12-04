<?php

namespace App\Models;

use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockLedgerEntry;
use DomainException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Bag extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    protected $with = ['herb'];

    protected $casts = [
        'bestbefore' => 'date:Y-m-d',
        'steamed' => 'date:Y-m-d',
    ];

    /**
     * Until deliveries are received through a dedicated action, every bag
     * resolves its supplier lot from its herb, supplier and charge on creation.
     */
    protected static function booted(): void
    {
        static::creating(function (self $bag): void {
            if ($bag->lot_id !== null) {
                return;
            }

            $herb = Herb::find($bag->herb_id);
            $deliverySupplierId = $bag->delivery_id !== null
                ? Delivery::whereKey($bag->delivery_id)->value('supplier_id')
                : null;
            $supplierId = $deliverySupplierId ?? $herb?->supplier_id;

            if ($herb === null || $supplierId === null) {
                throw new DomainException('A bag needs a herb and a supplier to resolve its lot.');
            }

            $bag->lot_id = Lot::resolveFor(
                itemId: $herb->item_id,
                supplierId: $supplierId,
                supplierLotNumber: (string) $bag->charge,
                isOrganic: (bool) ($bag->bio ?? true),
            )->id;
        });
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /**
     * This sack's materialised stock per location. Read-only: balances
     * change only through the InventoryLedger.
     */
    public function stockBalances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    /**
     * Every ledger movement of this sack.
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(StockLedgerEntry::class);
    }

    public function title(): Attribute
    {
        return new Attribute(get: fn () => $this->herb->name.' '.$this->specification.' ('.$this->charge.')');
    }

    /**
     * Book the bag's remaining grams as waste and soft-delete it. The
     * remainder is floored to whole grams and clamped at zero, so a bag that
     * was already overdrawn never records negative waste and a fractional
     * remainder is never rounded up past what is physically left.
     */
    public function discard(): bool
    {
        $this->update(['trashed' => max(0, (int) floor($this->getCurrent()))]);

        return $this->delete();
    }

    /**
     * Returns the current amount in this bag in g
     */
    public function getCurrent(): float
    {
        return $this->size - (float) $this->ingredients->sum('amount');
    }

    /**
     * Get the computed identifier of this bag.
     */
    public function identifier(): Attribute
    {
        return new Attribute(get: function () {
            return $this->specification.' '.$this->herb->fullname.$this->getSizeInKilo();
        });
    }

    /**
     * Returns the size formatted in kg
     */
    public function getSizeInKilo(): string
    {
        return sprintf('%.1fkg', $this->size / 1000);
    }

    /**
     * Returns the herb that this bag contains
     */
    public function herb(): BelongsTo
    {
        return $this->belongsTo(Herb::class);
    }

    /**
     * Returns the delivery this bag was delivered in
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /**
     * Returns all the Ingredients where this bag is used in an efficient manner.
     * (Hopefully 1 query for all... not...)
     */
    public function getIngredientsWithRelations(): Collection
    {
        return $this->ingredients()
            ->with(['position.bottle'])
            ->get()
            ->sortBy(['position.bottle.date', 'position.variant.product.name']);
    }

    /**
     * Returns the relation with all the Ingredients where this bag is used
     */
    public function ingredients(): HasMany
    {
        return $this->hasMany(Ingredient::class);
    }

    /**
     * The date this bag was most recently drawn from into a bottling, or null
     * if it has never been used. Walks ingredients -> position -> bottle.
     */
    public function lastBottledAt(): ?Carbon
    {
        return $this->ingredients
            ->map(fn (Ingredient $i) => $i->position?->bottle?->date)
            ->filter()
            ->max();
    }

    /**
     * Returns the current amount used by compound products
     */
    public function getCompoundUsage(): float
    {
        return (float) $this->ingredients
            ->filter(fn (Ingredient $ingredient) => $ingredient->position->variant->product->type->compound)
            ->sum('amount');
    }

    /**
     * Returns the current amount used by non-compound products
     */
    public function getNonCompoundUsage(): float
    {
        return (float) $this->ingredients
            ->reject(fn (Ingredient $ingredient) => $ingredient->position->variant->product->type->compound)
            ->sum('amount');
    }

    /**
     * Returns the current amount (With trashed) in percent
     */
    public function getCurrentPercentage(): float
    {
        return ($this->getCurrentWithTrashed() / $this->size) * 100;
    }

    /**
     * Returns the current amount in this bag in g,
     * taking also the trashed amount into account.
     */
    public function getCurrentWithTrashed(): float
    {
        return $this->getCurrent() - $this->trashed;
    }

    /**
     * Returns the size formatted in g
     */
    public function getSizeInGramm(): string
    {
        return sprintf('%ug', $this->size);
    }
}

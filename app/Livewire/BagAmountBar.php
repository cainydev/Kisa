<?php

namespace App\Livewire;

use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Bag;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

class BagAmountBar extends Component
{
    public Bag $bag;

    public float $total;

    public float $free;

    public float $used;

    public float $trashed;

    /**
     * Read the remaining stock from the ledger instead of the legacy columns.
     */
    public bool $fromLedger = false;

    public function mount(Bag $bag, bool $fromLedger = false): void
    {
        $this->bag = $bag;
        $this->fromLedger = $fromLedger;
        $this->recalculate();
    }

    public function recalculate(): void
    {
        $this->total = $this->bag->size;
        $this->trashed = max(0, $this->bag->trashed);
        $this->free = $this->fromLedger ? $this->ledgerFree() : $this->bag->getCurrentWithTrashed();
        $this->used = max(0, $this->bag->size - $this->free - $this->trashed);
    }

    /**
     * What the ledger holds for the container across its internal locations.
     */
    private function ledgerFree(): float
    {
        $total = StockBalance::query()
            ->where('bag_id', $this->bag->id)
            ->whereHas('location', fn ($query) => $query->where('type', LocationType::Internal->value))
            ->get()
            ->sum(fn (StockBalance $balance): int => Thousandths::parse($balance->getRawOriginal('quantity_on_hand')));

        return $total / Thousandths::SCALE;
    }

    #[On('bag.{bag.id}.updated')]
    public function refresh(): void
    {
        $this->js('console.log("refreshed")');
        $this->bag->refresh();
        $this->recalculate();
    }

    public function render(): ?View
    {
        return view('livewire.bag-amount-bar');
    }
}

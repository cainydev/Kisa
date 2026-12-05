<?php

namespace App\Livewire;

use App\Domain\Catalog\Models\RecipeLine;
use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Bag;
use App\Support\Weight;
use DomainException;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Pick the containers a batch draws each recipe material from: one click on
 * a container takes what the material still needs from it, a second
 * container covers the rest, a click on a picked container drops it again.
 * Read-only once the batch is posted.
 */
class BatchMaterialPicker extends Component
{
    #[Locked]
    public int $batchId;

    /** The material (item id) whose containers are shown. */
    public ?int $itemId = null;

    /**
     * Containers picked for the current material. The browser flips this
     * optimistically on click; every render resets it to what was saved.
     *
     * @var list<int>
     */
    public array $pickedIds = [];

    /**
     * Authoritative snapshot for the current material so Alpine can animate
     * bars and weight inputs optimistically on frame 0 and reconcile cleanly.
     *
     * @var array{
     *     itemId: int|null,
     *     editable: bool,
     *     required: int,
     *     containers: array<string, array{total: float, trashed: float, used: float, available: float, availableT: int}>,
     *     draws: array<string, int>,
     * }
     */
    #[Locked]
    public array $pickerSnapshot = [];

    public function mount(int $batchId): void
    {
        $this->batchId = $batchId;
        $this->itemId = $this->lines->first()?->item_id;
    }

    #[Computed]
    public function batch(): ProductionBatch
    {
        return ProductionBatch::query()
            ->with(['outputs', 'allocations.bag', 'recipeVersion.lines.item.herb'])
            ->findOrFail($this->batchId);
    }

    /**
     * @return Collection<int, RecipeLine>
     */
    #[Computed]
    public function lines(): Collection
    {
        return $this->batch->recipeVersion?->lines->values() ?? collect();
    }

    public function isEditable(): bool
    {
        return $this->batch->status->canAllocate();
    }

    /**
     * One wizard step per material: its required weight, and what is still
     * missing once a first container was picked.
     *
     * @return list<array{key: int, label: string, description: string, badge: string|null}>
     */
    #[Computed]
    public function steps(): array
    {
        $required = $this->batch->requiredMaterials();
        $allocated = $this->batch->allocatedMaterials();

        return $this->lines
            ->map(function (RecipeLine $line) use ($required, $allocated): array {
                $missing = ($required[$line->item_id] ?? 0) - ($allocated[$line->item_id] ?? 0);

                return [
                    'key' => $line->item_id,
                    'label' => $line->item->herb?->name ?? "Rohstoff #{$line->item_id}",
                    'description' => Weight::exact($required[$line->item_id] ?? 0),
                    'badge' => $this->isEditable() && ($allocated[$line->item_id] ?? 0) > 0 && $missing > PostProductionBatch::TOLERANCE
                        ? 'Noch '.Weight::exact($missing).' offen'
                        : null,
                ];
            })
            ->all();
    }

    /**
     * Materials whose allocation covers the recipe within tolerance.
     *
     * @return list<int>
     */
    #[Computed]
    public function completedSteps(): array
    {
        $required = $this->batch->requiredMaterials();
        $allocated = $this->batch->allocatedMaterials();

        return $this->lines
            ->filter(fn (RecipeLine $line): bool => ($allocated[$line->item_id] ?? 0) > 0
                && ($allocated[$line->item_id] ?? 0) >= ($required[$line->item_id] ?? 0) - PostProductionBatch::TOLERANCE)
            ->pluck('item_id')
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, BatchAllocation> the current material's allocations, keyed by container id
     */
    #[Computed]
    public function allocations(): Collection
    {
        return $this->batch->allocations->where('item_id', $this->itemId)->keyBy('bag_id');
    }

    /**
     * Thousandths the current material still needs.
     */
    #[Computed]
    public function remaining(): int
    {
        $required = $this->batch->requiredMaterials()[$this->itemId] ?? 0;

        return $required - $this->allocatedThousandths($this->allocations);
    }

    /**
     * The containers to pick from: released lots with stock in the
     * warehouse, plus any already picked, fullest first. Once posted, only
     * the containers that were drawn.
     *
     * @return Collection<int, array{bag: Bag, available: int}>
     */
    #[Computed]
    public function containers(): Collection
    {
        if ($this->itemId === null) {
            return collect();
        }

        $available = StockBalance::query()
            ->where('location_id', StockLocation::byCode(LocationCode::Warehouse)->id)
            ->where('item_id', $this->itemId)
            ->when(
                $this->isEditable(),
                fn ($query) => $query->where(fn ($inner) => $inner
                    ->where(fn ($stocked) => $stocked
                        ->where('quantity_on_hand', '>', 0)
                        ->whereHas('lot', fn ($lot) => $lot->where('status', LotStatus::Unrestricted->value)))
                    ->orWhereIn('bag_id', $this->allocations->keys())),
                fn ($query) => $query->whereIn('bag_id', $this->allocations->keys()),
            )
            ->get()
            ->mapWithKeys(fn (StockBalance $balance): array => [
                $balance->bag_id => Thousandths::parse($balance->getRawOriginal('quantity_on_hand')),
            ]);

        return Bag::withTrashed()
            ->with(['herb', 'lot'])
            ->whereKey($available->keys()->merge($this->allocations->keys())->unique())
            ->get()
            ->map(fn (Bag $bag): array => ['bag' => $bag, 'available' => $available->get($bag->id, 0)])
            ->sortByDesc('available')
            ->values();
    }

    /**
     * One click on a container: drop it when picked, otherwise take what the
     * material still needs from it (all of it, if it holds less). When the
     * material is already covered, the click replaces the selection.
     */
    public function toggle(int $bagId): void
    {
        if (! $this->isEditable() || $this->itemId === null) {
            return;
        }

        $rows = $this->allocations->map(fn (BatchAllocation $allocation): array => [
            'planned' => Thousandths::parse($allocation->getRawOriginal('planned_quantity')),
            'actual' => Thousandths::parse($allocation->getRawOriginal('actual_quantity')),
        ]);

        if ($rows->has($bagId)) {
            $this->allocate($rows->except($bagId));

            return;
        }

        $required = $this->batch->requiredMaterials()[$this->itemId] ?? 0;
        $remaining = $this->remaining;

        if ($remaining <= 0) {
            $rows = collect();
            $remaining = $required;
        }

        $available = $this->containers->firstWhere('bag.id', $bagId)['available'] ?? 0;
        $take = min($available, $remaining);

        if ($take <= 0) {
            Notification::make()->warning()->title('Dieses Gebinde ist leer.')->send();

            return;
        }

        $this->allocate($rows->put($bagId, ['planned' => $take, 'actual' => $take]));
    }

    /**
     * Figures for a container's amount bar, in grams: wasted, used elsewhere,
     * drawn by this mix, and still free after this mix.
     *
     * @param  array{bag: Bag, available: int}  $row
     * @return array{total: float, trashed: float, used: float, draw: float, free: float}
     */
    public function barFor(array $row): array
    {
        $bag = $row['bag'];
        $available = $row['available'] / Thousandths::SCALE;
        $allocation = $this->allocations->get($bag->id);
        $draw = $allocation !== null && $this->isEditable()
            ? min($available, Thousandths::parse($allocation->getRawOriginal('actual_quantity')) / Thousandths::SCALE)
            : 0.0;
        $trashed = (float) max(0, $bag->trashed);

        return [
            'total' => (float) $bag->size,
            'trashed' => $trashed,
            'used' => max(0, $bag->size - $trashed - $available),
            'draw' => $draw,
            'free' => max(0, $available - $draw),
        ];
    }

    /**
     * Record the actually weighed quantity of a picked container.
     */
    public function weigh(int $bagId, string|int|float|null $grams): void
    {
        if (! $this->isEditable() || ! $this->allocations->has($bagId) || blank($grams)) {
            return;
        }

        $rows = $this->allocations->map(fn (BatchAllocation $allocation): array => [
            'planned' => Thousandths::parse($allocation->getRawOriginal('planned_quantity')),
            'actual' => Thousandths::parse($allocation->getRawOriginal('actual_quantity')),
        ]);

        $actual = Thousandths::parse(str_replace(',', '.', (string) $grams));
        $this->allocate($rows->put($bagId, [...$rows->get($bagId), 'actual' => $actual]));
    }

    public function previousMaterial(): void
    {
        $this->moveMaterial(-1);
    }

    public function nextMaterial(): void
    {
        $this->moveMaterial(1);
    }

    public function isFirstMaterial(): bool
    {
        return $this->lines->first()?->item_id === $this->itemId;
    }

    public function isLastMaterial(): bool
    {
        return $this->lines->last()?->item_id === $this->itemId;
    }

    public function isCurrentMaterialCompleted(): bool
    {
        return $this->itemId !== null && in_array($this->itemId, $this->completedSteps, true);
    }

    public function grams(int $thousandths): string
    {
        return Weight::exact($thousandths);
    }

    /**
     * The grams a picked container draws, as a plain number for the input.
     */
    public function inputValue(BatchAllocation $allocation): string
    {
        $formatted = Thousandths::format(Thousandths::parse($allocation->getRawOriginal('actual_quantity')));

        return rtrim(rtrim($formatted, '0'), '.');
    }

    /**
     * @param  Collection<int, BatchAllocation>  $allocations
     */
    private function allocatedThousandths(Collection $allocations): int
    {
        return $allocations->sum(fn (BatchAllocation $allocation): int => Thousandths::parse($allocation->getRawOriginal('actual_quantity')));
    }

    private function moveMaterial(int $step): void
    {
        $keys = $this->lines->pluck('item_id')->values();
        $index = $keys->search($this->itemId);
        $target = $keys->get($index + $step);

        if ($target !== null) {
            $this->itemId = $target;
            $this->forget();
        }
    }

    /**
     * @param  Collection<int, array{planned: int, actual: int}>  $rows  keyed by container id
     */
    private function allocate(Collection $rows): void
    {
        $completedBefore = $this->completedSteps;

        try {
            app(AllocateContainersToBatch::class)->execute(
                $this->batch,
                $this->itemId,
                $rows->map(fn (array $row, int $bagId): AllocationInput => new AllocationInput(
                    $bagId,
                    Thousandths::format($row['planned']),
                    Thousandths::format($row['actual']),
                ))->values()->all(),
            );
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Nicht möglich')->body($e->getMessage())->send();
        }

        $this->forget();

        // The page only shows whether every material is covered, so it only
        // needs to re-render when that changes.
        if ($this->completedSteps !== $completedBefore) {
            $this->dispatch('batch-allocations-updated', batchId: $this->batchId);
        }
    }

    private function forget(): void
    {
        unset($this->batch, $this->lines, $this->steps, $this->completedSteps, $this->allocations, $this->remaining, $this->containers);
    }

    public function updatedItemId(): void
    {
        $this->forget();
    }

    public function render(): View
    {
        $this->pickedIds = $this->allocations->keys()->map(fn ($id): int => (int) $id)->values()->all();
        $this->pickerSnapshot = $this->buildPickerSnapshot();

        return view('livewire.batch-material-picker');
    }

    /**
     * @return array{
     *     itemId: int|null,
     *     editable: bool,
     *     required: int,
     *     containers: array<string, array{total: float, trashed: float, used: float, available: float, availableT: int}>,
     *     draws: array<string, int>,
     * }
     */
    private function buildPickerSnapshot(): array
    {
        $containers = [];

        foreach ($this->containers as $row) {
            $bag = $row['bag'];
            $availableGrams = $row['available'] / Thousandths::SCALE;
            $trashed = (float) max(0, $bag->trashed);

            $containers[(string) $bag->id] = [
                'total' => (float) $bag->size,
                'trashed' => $trashed,
                'used' => max(0.0, $bag->size - $trashed - $availableGrams),
                'available' => $availableGrams,
                'availableT' => $row['available'],
            ];
        }

        $draws = [];

        foreach ($this->allocations as $bagId => $allocation) {
            $draws[(string) $bagId] = Thousandths::parse($allocation->getRawOriginal('actual_quantity'));
        }

        return [
            'itemId' => $this->itemId,
            'editable' => $this->isEditable(),
            'required' => $this->batch->requiredMaterials()[$this->itemId] ?? 0,
            'containers' => $containers,
            'draws' => $draws,
        ];
    }
}

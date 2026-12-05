<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Exceptions\InsufficientStockException;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Support\Thousandths;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Assign the containers a batch draws one material from, replacing any
 * earlier assignment for that material. A material may be split over any
 * number of containers and lots.
 */
class AllocateContainersToBatch
{
    /**
     * @param  list<AllocationInput>  $allocations
     *
     * @throws DomainException when the batch, material or a container cannot be used
     * @throws InsufficientStockException when a container holds less than its actual quantity
     */
    public function execute(ProductionBatch $batch, int $itemId, array $allocations): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $itemId, $allocations): ProductionBatch {
            $batch = ProductionBatch::query()->whereKey($batch->id)->lockForUpdate()->with('recipeVersion.lines')->firstOrFail();

            if (! $batch->status->canAllocate()) {
                throw new DomainException("Einem Ansatz im Status „{$batch->status->getLabel()}“ können keine Gebinde zugewiesen werden.");
            }

            if ($batch->recipeVersion === null || ! $batch->recipeVersion->lines->contains('item_id', $itemId)) {
                throw new DomainException("Rohstoff #{$itemId} gehört nicht zum Rezept dieses Ansatzes.");
            }

            $containerIds = array_map(fn (AllocationInput $input): int => $input->containerId, $allocations);

            if (count($containerIds) !== count(array_unique($containerIds))) {
                throw new DomainException('Jedes Gebinde kann nur einmal pro Rohstoff zugewiesen werden.');
            }

            $warehouse = StockLocation::byCode(LocationCode::Warehouse);
            $rows = [];

            foreach ($allocations as $input) {
                $planned = Thousandths::parse($input->plannedQuantity);
                $actual = Thousandths::parse($input->actualQuantity ?? $input->plannedQuantity);

                if ($planned < 0 || $actual <= 0) {
                    throw new DomainException('Die geplante Menge darf nicht negativ und die tatsächliche Menge muss positiv sein.');
                }

                $container = StockContainer::query()->with('lot')->findOrFail($input->containerId);

                if ($container->lot->item_id !== $itemId) {
                    throw new DomainException("Gebinde #{$container->id} enthält nicht Rohstoff #{$itemId}.");
                }

                if (! $container->lot->status->canConsume()) {
                    throw new DomainException("Charge {$container->lot->supplier_lot_number} ist nicht freigegeben ({$container->lot->status->value}).");
                }

                $onHand = StockBalance::where('balance_key', StockBalance::makeKey($warehouse->id, $itemId, $container->lot_id, $container->id))
                    ->value('quantity_on_hand');
                $available = Thousandths::parse($onHand ?? 0);

                if ($available < $actual) {
                    throw new InsufficientStockException(
                        itemId: $itemId,
                        locationCode: LocationCode::Warehouse->value,
                        lotId: $container->lot_id,
                        containerId: $container->id,
                        available: Thousandths::format($available),
                        requested: Thousandths::format($actual),
                    );
                }

                $rows[] = [
                    'allocation_key' => BatchAllocation::makeKey($batch->id, $itemId, $container->lot_id, $container->id),
                    'item_id' => $itemId,
                    'lot_id' => $container->lot_id,
                    'container_id' => $container->id,
                    'planned_quantity' => Thousandths::format($planned),
                    'actual_quantity' => Thousandths::format($actual),
                ];
            }

            $batch->allocations()->where('item_id', $itemId)->get()->each->delete();

            foreach ($rows as $row) {
                $batch->allocations()->create($row);
            }

            if ($batch->status === BatchStatus::Confirmed && $rows !== []) {
                $batch->update(['status' => BatchStatus::InProgress]);
            }

            return $batch->fresh(['allocations.lot', 'allocations.container']);
        });
    }
}

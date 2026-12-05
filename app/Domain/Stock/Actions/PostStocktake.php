<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\DTOs\StocktakeLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Domain\Stock\Support\PooledStock;
use App\Domain\Stock\Support\Thousandths;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Book a stocktake (Inventur) in one transaction: every counted container
 * whose count differs from its live stock is corrected, a container counted
 * at zero is closed, and every counted pooled item (packaging) is set to its
 * count. Positions that match are left alone. Any refusal rolls back all.
 */
class PostStocktake
{
    public function __construct(
        private PostInventoryAdjustment $adjust,
        private CloseEmptyContainer $close,
        private PostPooledInventoryAdjustment $adjustPooled,
        private StockQuery $stock,
    ) {}

    /**
     * @param  array<int, int|float|string>  $containerCounts  container id => counted quantity
     * @param  array<int, int|float|string>  $pooledCounts  pooled item id => counted quantity
     * @return list<StocktakeLine> every counted position, booked or unchanged
     *
     * @throws DomainException when a container is not open, an item not pooled, or a count negative
     */
    public function execute(
        array $containerCounts,
        array $pooledCounts = [],
        StockMovementReason $reason = StockMovementReason::Stocktake,
        ?CarbonInterface $occurredAt = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): array {
        return DB::transaction(function () use ($containerCounts, $pooledCounts, $reason, $occurredAt, $actor, $actorSource, $note): array {
            $lines = [];
            $occurredAt ??= now();

            $containers = StockContainer::query()->with(['item', 'lot'])->whereKey(array_keys($containerCounts))->lockForUpdate()->get()->keyBy('id');
            $warehouse = $this->stock->onHandByContainer($containers->keys(), LocationCode::Warehouse);
            $quarantine = $this->stock->onHandByContainer($containers->keys(), LocationCode::Quarantine);
            $closeReason = in_array($reason, CloseEmptyContainer::REASONS, true) ? $reason : StockMovementReason::Stocktake;

            foreach ($containerCounts as $id => $countedQuantity) {
                $container = $containers->get($id) ?? throw new DomainException("Gebinde #{$id} gibt es nicht.");

                if (! $container->isOpen()) {
                    throw new DomainException("Gebinde #{$id} (Charge {$container->charge}) ist nicht mehr offen.");
                }

                $counted = $this->parseCount($countedQuantity, $container->label());
                $inWarehouse = Thousandths::parse($warehouse->get($id, 0.0));
                $inQuarantine = Thousandths::parse($quarantine->get($id, 0.0));
                $expected = $inWarehouse + $inQuarantine;
                $document = null;
                $closed = false;

                if ($counted === 0) {
                    $document = $this->close->execute($container, $closeReason, $occurredAt, $actor, $actorSource, $note);
                    $closed = true;
                } elseif ($counted !== $expected) {
                    $document = $this->adjust->execute(
                        $container,
                        Thousandths::format($counted - $expected),
                        $reason,
                        $occurredAt,
                        $inWarehouse === 0 && $inQuarantine > 0 ? LocationCode::Quarantine : LocationCode::Warehouse,
                        $actor,
                        $actorSource,
                        $note,
                    );
                }

                $lines[] = new StocktakeLine(
                    label: $container->label(),
                    unit: $container->item?->base_unit?->symbol() ?? 'g',
                    expected: $expected,
                    counted: $counted,
                    closed: $closed,
                    document: $document,
                    containerId: $container->id,
                    itemId: $container->item_id,
                );
            }

            $items = Item::query()->whereKey(array_keys($pooledCounts))->get()->keyBy('id');

            foreach ($pooledCounts as $id => $countedQuantity) {
                $item = $items->get($id) ?? throw new DomainException("Artikel #{$id} gibt es nicht.");
                PooledStock::assertPooled($item);

                $counted = $this->parseCount($countedQuantity, $item->displayName());
                $expected = PooledStock::onHand($item, lock: true);

                $lines[] = new StocktakeLine(
                    label: $item->displayName(),
                    unit: $item->base_unit->symbol(),
                    expected: $expected,
                    counted: $counted,
                    document: $this->adjustPooled->execute($item, Thousandths::format($counted), $reason, $occurredAt, $actor, $actorSource, $note),
                    itemId: $item->id,
                );
            }

            return $lines;
        });
    }

    private function parseCount(int|float|string $quantity, string $label): int
    {
        $counted = Thousandths::parse($quantity);

        if ($counted < 0) {
            throw new DomainException("{$label}: der gezählte Bestand kann nicht negativ sein.");
        }

        return $counted;
    }
}

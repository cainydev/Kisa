<?php

namespace App\Domain\Stock\Services;

use App\Domain\Stock\DTOs\ContainerBreakdown;
use App\Domain\Stock\DTOs\ItemStock;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Domain\Stock\Support\Thousandths;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * The one read path for physical stock. Every figure comes from the
 * materialised stock_balances (and, for the loss share of a container, the
 * ledger entries), in a fixed number of grouped queries however many items
 * or containers are asked for.
 */
class StockQuery
{
    /**
     * Unrestricted, quarantined and total internal stock per item. Items
     * without any balance are absent unless asked for by id.
     *
     * @param  iterable<int>|null  $itemIds  null for every item
     * @return Collection<int, ItemStock> keyed by item id
     */
    public function onHandByItem(?iterable $itemIds = null): Collection
    {
        $ids = $itemIds === null ? null : collect($itemIds)->map(fn ($id): int => (int) $id)->unique()->values();

        $rows = StockBalance::query()
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_balances.location_id')
            ->whereIn('stock_locations.code', [LocationCode::Warehouse->value, LocationCode::Quarantine->value])
            ->when($ids !== null, fn ($query) => $query->whereIn('stock_balances.item_id', $ids))
            ->groupBy('stock_balances.item_id', 'stock_locations.code')
            ->selectRaw('stock_balances.item_id as item_id, stock_locations.code as code, SUM(stock_balances.quantity_on_hand) as quantity')
            ->toBase()
            ->get()
            ->groupBy('item_id');

        $stock = ($ids ?? $rows->keys()->map(fn ($id): int => (int) $id))
            ->mapWithKeys(function (int $itemId) use ($rows): array {
                $byCode = collect($rows->get($itemId, []))->pluck('quantity', 'code');

                return [$itemId => new ItemStock(
                    itemId: $itemId,
                    unrestricted: $this->grams($byCode->get(LocationCode::Warehouse->value)),
                    quarantined: $this->grams($byCode->get(LocationCode::Quarantine->value)),
                )];
            });

        return $stock;
    }

    /**
     * Stock per item at one location, or summed over a location type.
     *
     * @param  iterable<int>|null  $itemIds
     * @return Collection<int, float> item id => quantity
     */
    public function quantityByItem(LocationCode|LocationType $scope, ?iterable $itemIds = null): Collection
    {
        return StockBalance::query()
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_balances.location_id')
            ->when($scope instanceof LocationCode, fn ($query) => $query->where('stock_locations.code', $scope->value))
            ->when($scope instanceof LocationType, fn ($query) => $query->where('stock_locations.type', $scope->value))
            ->when($itemIds !== null, fn ($query) => $query->whereIn('stock_balances.item_id', collect($itemIds)->all()))
            ->groupBy('stock_balances.item_id')
            ->selectRaw('stock_balances.item_id as item_id, SUM(stock_balances.quantity_on_hand) as quantity')
            ->toBase()
            ->pluck('quantity', 'item_id')
            ->map(fn ($quantity): float => $this->grams($quantity))
            ->mapWithKeys(fn (float $quantity, $itemId): array => [(int) $itemId => $quantity]);
    }

    /**
     * Live stock per container over the internal locations (or one location).
     *
     * @param  iterable<int>  $containerIds
     * @return Collection<int, float> container id => quantity; containers without stock are 0
     */
    public function onHandByContainer(iterable $containerIds, ?LocationCode $at = null): Collection
    {
        $ids = collect($containerIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $quantities = StockBalance::query()
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_balances.location_id')
            ->when($at !== null, fn ($query) => $query->where('stock_locations.code', $at->value))
            ->when($at === null, fn ($query) => $query->where('stock_locations.type', LocationType::Internal->value))
            ->whereIn('stock_balances.container_id', $ids)
            ->groupBy('stock_balances.container_id')
            ->selectRaw('stock_balances.container_id as container_id, SUM(stock_balances.quantity_on_hand) as quantity')
            ->toBase()
            ->pluck('quantity', 'container_id');

        return $ids->mapWithKeys(fn (int $id): array => [$id => $this->grams($quantities->get($id))]);
    }

    /**
     * A correlated subquery for a container's live internal stock, to select
     * it alongside container rows without a query per row.
     */
    public static function remainingSubquery(string $containerIdColumn): QueryBuilder
    {
        return StockBalance::query()
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_balances.location_id')
            ->where('stock_locations.type', LocationType::Internal->value)
            ->whereColumn('stock_balances.container_id', $containerIdColumn)
            ->selectRaw('COALESCE(SUM(stock_balances.quantity_on_hand), 0)')
            ->toBase();
    }

    /**
     * A correlated subquery for an item's live internal stock, to select it
     * alongside item rows without a query per row.
     */
    public static function itemOnHandSubquery(string $itemIdColumn): QueryBuilder
    {
        return StockBalance::query()
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_balances.location_id')
            ->where('stock_locations.type', LocationType::Internal->value)
            ->whereColumn('stock_balances.item_id', $itemIdColumn)
            ->selectRaw('COALESCE(SUM(stock_balances.quantity_on_hand), 0)')
            ->toBase();
    }

    /**
     * Initial, trashed, used and free quantity per container, from the
     * received quantity, the ledger's losses and the live balance.
     *
     * @param  iterable<int>  $containerIds
     * @return Collection<int, ContainerBreakdown> keyed by container id
     */
    public function containerBreakdown(iterable $containerIds): Collection
    {
        $ids = collect($containerIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $initial = StockContainer::query()->whereKey($ids)->pluck('initial_quantity', 'id');
        $free = $this->onHandByContainer($ids);
        $lost = $this->lossesByContainer($ids);

        return $ids
            ->filter(fn (int $id): bool => $initial->has($id))
            ->mapWithKeys(function (int $id) use ($initial, $free, $lost): array {
                $total = (float) $initial->get($id);
                $remaining = $free->get($id, 0.0);
                $trashed = $lost->get($id, 0.0);

                return [$id => new ContainerBreakdown(
                    containerId: $id,
                    initial: $total,
                    trashed: $trashed,
                    used: round(max($total - $remaining - $trashed, 0.0), 3),
                    free: $remaining,
                )];
            });
    }

    /**
     * When each container was last drawn from for production (reversed
     * draws excluded); containers never used are absent.
     *
     * @param  iterable<int>  $containerIds
     * @return Collection<int, CarbonImmutable>
     */
    public function lastIssuedAtByContainer(iterable $containerIds): Collection
    {
        $ids = collect($containerIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        return StockLedgerEntry::query()
            ->join('stock_documents as documents', 'documents.id', '=', 'stock_ledger_entries.stock_document_id')
            ->leftJoin('stock_documents as reversals', 'reversals.reverses_document_id', '=', 'documents.id')
            ->where('documents.type', StockDocumentType::ProductionIssue->value)
            ->whereNull('reversals.id')
            ->whereIn('stock_ledger_entries.container_id', $ids)
            ->groupBy('stock_ledger_entries.container_id')
            ->selectRaw('stock_ledger_entries.container_id as container_id, MAX(stock_ledger_entries.occurred_at) as last_issued_at')
            ->toBase()
            ->pluck('last_issued_at', 'container_id')
            ->mapWithKeys(fn ($date, $id): array => [(int) $id => CarbonImmutable::parse($date)]);
    }

    /**
     * Quantity booked as lost per container, net of reversed losses.
     *
     * @param  Collection<int, int>  $ids
     * @return Collection<int, float>
     */
    private function lossesByContainer(Collection $ids): Collection
    {
        return StockLedgerEntry::query()
            ->join('stock_documents as documents', 'documents.id', '=', 'stock_ledger_entries.stock_document_id')
            ->leftJoin('stock_documents as reversed', 'reversed.id', '=', 'documents.reverses_document_id')
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_ledger_entries.location_id')
            ->where('stock_locations.type', LocationType::Internal->value)
            ->whereIn('stock_ledger_entries.container_id', $ids)
            ->where(fn ($query) => $query
                ->where('documents.type', StockDocumentType::Loss->value)
                ->orWhere(fn ($reversal) => $reversal
                    ->where('documents.type', StockDocumentType::Reversal->value)
                    ->where('reversed.type', StockDocumentType::Loss->value)))
            ->groupBy('stock_ledger_entries.container_id')
            ->selectRaw('stock_ledger_entries.container_id as container_id, -SUM(stock_ledger_entries.quantity) as quantity')
            ->toBase()
            ->pluck('quantity', 'container_id')
            ->mapWithKeys(fn ($quantity, $id): array => [(int) $id => max($this->grams($quantity), 0.0)]);
    }

    private function grams(int|float|string|null $quantity): float
    {
        return $quantity === null ? 0.0 : Thousandths::parse($quantity) / Thousandths::SCALE;
    }
}

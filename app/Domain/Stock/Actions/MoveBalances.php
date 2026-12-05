<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Move the whole of the given balances to one location in a single document:
 * releasing quarantine, blocking a lot, draining a container to scrap.
 */
class MoveBalances
{
    public function __construct(private InventoryLedger $ledger) {}

    /**
     * @param  Collection<int, StockBalance>  $balances  balances to empty; non-positive ones are skipped
     */
    public function execute(
        Collection $balances,
        LocationCode $to,
        StockDocumentType $type,
        ?StockMovementReason $reason = null,
        ?CarbonInterface $occurredAt = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): ?StockDocument {
        $destination = StockLocation::byCode($to);

        $lines = $balances
            ->filter(fn (StockBalance $balance): bool => Thousandths::parse($balance->getRawOriginal('quantity_on_hand')) > 0)
            ->sortBy('balance_key')
            ->map(fn (StockBalance $balance): StockTransferLine => new StockTransferLine(
                itemId: $balance->item_id,
                quantity: $balance->getRawOriginal('quantity_on_hand'),
                fromLocationId: $balance->location_id,
                toLocationId: $destination->id,
                lotId: $balance->lot_id,
                containerId: $balance->container_id,
            ))
            ->values()
            ->all();

        if ($lines === []) {
            return null;
        }

        return $this->ledger->post(new StockDocumentDraft(
            type: $type,
            occurredAt: $occurredAt ?? now(),
            lines: $lines,
            reason: $reason,
            actor: $actor,
            actorSource: $actorSource,
            referenceType: $referenceType,
            referenceId: $referenceId,
            note: $note,
        ));
    }

    /**
     * Positive balances at one internal location, filtered by lot, container or delivery.
     *
     * @param  array{lot_id?: int, container_id?: int, container_ids?: list<int>}  $scope
     * @return Collection<int, StockBalance>
     */
    public static function positiveAt(LocationCode $location, array $scope): Collection
    {
        return StockBalance::query()
            ->where('location_id', StockLocation::byCode($location)->id)
            ->where('quantity_on_hand', '>', 0)
            ->when(isset($scope['lot_id']), fn ($query) => $query->where('lot_id', $scope['lot_id']))
            ->when(isset($scope['container_id']), fn ($query) => $query->where('container_id', $scope['container_id']))
            ->when(isset($scope['container_ids']), fn ($query) => $query->whereIn('container_id', $scope['container_ids']))
            ->orderBy('balance_key')
            ->get();
    }
}

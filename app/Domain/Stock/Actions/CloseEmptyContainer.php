<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Close a container (Gebinde ist leer / Entsorgen): whatever the ledger still
 * holds for it is booked as lost and the container is discarded. Closing a
 * closed container does nothing.
 */
class CloseEmptyContainer
{
    public const REASONS = [
        StockMovementReason::Discard,
        StockMovementReason::FillVariance,
        StockMovementReason::Expired,
        StockMovementReason::Spillage,
        StockMovementReason::Moisture,
        StockMovementReason::Stocktake,
    ];

    public function __construct(private MoveBalances $moveBalances) {}

    /**
     * @return StockDocument|null the loss, or null when nothing was left or the container was already closed
     *
     * @throws DomainException when the reason cannot close a container
     */
    public function execute(
        StockContainer $container,
        StockMovementReason $reason = StockMovementReason::Discard,
        ?CarbonInterface $occurredAt = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): ?StockDocument {
        if (! in_array($reason, self::REASONS, true)) {
            throw new DomainException("\"{$reason->value}\" ist kein Grund, ein Gebinde zu schließen.");
        }

        return DB::transaction(function () use ($container, $reason, $occurredAt, $actor, $actorSource, $note): ?StockDocument {
            $container = StockContainer::query()->with('lot')->lockForUpdate()->findOrFail($container->id);

            if (! $container->isOpen()) {
                return null;
            }

            $document = $this->moveBalances->execute(
                balances: MoveBalances::positiveAt(LocationCode::Warehouse, ['container_id' => $container->id])
                    ->concat(MoveBalances::positiveAt(LocationCode::Quarantine, ['container_id' => $container->id])),
                to: LocationCode::Scrap,
                type: StockDocumentType::Loss,
                reason: $reason,
                occurredAt: $occurredAt,
                referenceType: $container->getMorphClass(),
                referenceId: $container->id,
                actor: $actor,
                actorSource: $actorSource,
                note: $note,
            );

            $container->update(['status' => $document !== null ? ContainerStatus::Closed : ContainerStatus::Empty]);

            return $document;
        });
    }
}

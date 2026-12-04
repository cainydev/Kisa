<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockDocument;
use App\Models\Bag;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Close a sack (Sack ist leer / Entsorgen): whatever the ledger still holds
 * for it is booked as lost and the sack is discarded. Closing a closed sack
 * does nothing.
 */
class CloseEmptyContainer
{
    public const REASONS = [
        StockMovementReason::Discard,
        StockMovementReason::FillVariance,
        StockMovementReason::Expired,
        StockMovementReason::Spillage,
        StockMovementReason::Moisture,
    ];

    public function __construct(private MoveBalances $moveBalances) {}

    /**
     * @return StockDocument|null the loss, or null when nothing was left or the sack was already closed
     *
     * @throws DomainException when the reason cannot close a sack
     */
    public function execute(
        Bag $bag,
        StockMovementReason $reason = StockMovementReason::Discard,
        ?CarbonInterface $occurredAt = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): ?StockDocument {
        if (! in_array($reason, self::REASONS, true)) {
            throw new DomainException("\"{$reason->value}\" ist kein Grund, einen Sack zu schließen.");
        }

        return DB::transaction(function () use ($bag, $reason, $occurredAt, $actor, $actorSource, $note): ?StockDocument {
            $bag = Bag::withTrashed()->with(['herb', 'lot'])->lockForUpdate()->findOrFail($bag->id);

            if ($bag->trashed()) {
                return null;
            }

            $document = $this->moveBalances->execute(
                balances: MoveBalances::positiveAt(LocationCode::Warehouse, ['bag_id' => $bag->id])
                    ->concat(MoveBalances::positiveAt(LocationCode::Quarantine, ['bag_id' => $bag->id])),
                to: LocationCode::Scrap,
                type: StockDocumentType::Loss,
                reason: $reason,
                occurredAt: $occurredAt,
                referenceType: $bag->getMorphClass(),
                referenceId: $bag->id,
                actor: $actor,
                actorSource: $actorSource,
                note: $note,
            );

            // Legacy readers still read trashed and deleted_at.
            $bag->discard();

            return $document;
        });
    }
}

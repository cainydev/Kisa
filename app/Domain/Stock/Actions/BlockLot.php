<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockDocument;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Block a lot (Charge sperren): nothing of it may be consumed, and its
 * warehouse stock moves to quarantine.
 */
class BlockLot
{
    public function __construct(private MoveBalances $moveBalances) {}

    /**
     * @throws DomainException when no reason is given
     */
    public function execute(Lot $lot, string $reason, ?User $actor = null, ActorSource $actorSource = ActorSource::Ui): ?StockDocument
    {
        if (trim($reason) === '') {
            throw new DomainException('Bitte einen Grund für die Sperrung angeben.');
        }

        return DB::transaction(function () use ($lot, $reason, $actor, $actorSource): ?StockDocument {
            $lot = Lot::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();
            $lot->status = LotStatus::Blocked;
            $lot->notes = LotNotes::append($lot->notes, 'Gesperrt', $reason);
            $lot->save();

            return $this->moveBalances->execute(
                balances: MoveBalances::positiveAt(LocationCode::Warehouse, ['lot_id' => $lot->id]),
                to: LocationCode::Quarantine,
                type: StockDocumentType::Transfer,
                referenceType: $lot->getMorphClass(),
                referenceId: $lot->id,
                actor: $actor,
                actorSource: $actorSource,
                note: trim($reason),
            );
        });
    }
}

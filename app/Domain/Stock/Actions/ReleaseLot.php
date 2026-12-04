<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Release a lot (Charge freigeben): it may be consumed again, and its
 * quarantined stock moves back to the warehouse.
 */
class ReleaseLot
{
    public function __construct(private MoveBalances $moveBalances) {}

    public function execute(Lot $lot, ?string $note = null, ?User $actor = null, ActorSource $actorSource = ActorSource::Ui): ?StockDocument
    {
        return DB::transaction(function () use ($lot, $note, $actor, $actorSource): ?StockDocument {
            $lot = Lot::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();
            $lot->status = LotStatus::Unrestricted;

            if (filled($note)) {
                $lot->notes = LotNotes::append($lot->notes, 'Freigegeben', $note);
            }

            $lot->save();

            return $this->moveBalances->execute(
                balances: MoveBalances::positiveAt(LocationCode::Quarantine, ['lot_id' => $lot->id]),
                to: LocationCode::Warehouse,
                type: StockDocumentType::Transfer,
                referenceType: $lot->getMorphClass(),
                referenceId: $lot->id,
                actor: $actor,
                actorSource: $actorSource,
                note: $note ?? 'Charge freigegeben',
            );
        });
    }
}

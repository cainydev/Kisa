<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockDocument;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Release a delivery after its goods-inbound inspection: lots that were only
 * waiting for this inspection become unrestricted and the delivery's containers
 * move from quarantine to the warehouse. Blocked lots stay where they are.
 */
class ApproveDeliveryInspection
{
    public function __construct(private MoveBalances $moveBalances) {}

    public function execute(
        Delivery $delivery,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): ?StockDocument {
        return DB::transaction(function () use ($delivery, $actor, $actorSource, $note): ?StockDocument {
            $delivery = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            $delivery->bio_inspection = [...($delivery->bio_inspection ?? []), 'approved' => true];
            $delivery->save();

            $quarantined = MoveBalances::positiveAt(LocationCode::Quarantine, [
                'bag_ids' => $delivery->bags()->withTrashed()->pluck('id')->all(),
            ]);

            Lot::query()
                ->whereKey($quarantined->pluck('lot_id')->unique())
                ->where('status', LotStatus::QualityInspection->value)
                ->lockForUpdate()
                ->get()
                ->each(fn (Lot $lot) => $lot->update(['status' => LotStatus::Unrestricted]));

            $unrestricted = Lot::query()
                ->whereKey($quarantined->pluck('lot_id')->unique())
                ->where('status', LotStatus::Unrestricted->value)
                ->pluck('id');

            return $this->moveBalances->execute(
                balances: $quarantined->filter(fn (StockBalance $balance): bool => $unrestricted->contains($balance->lot_id)),
                to: LocationCode::Warehouse,
                type: StockDocumentType::Transfer,
                referenceType: $delivery->getMorphClass(),
                referenceId: $delivery->id,
                actor: $actor,
                actorSource: $actorSource,
                note: $note ?? 'Wareneingang freigegeben',
            );
        });
    }
}

<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Bag;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Book part of a container as lost (Verlust): spilled, sampled, dried out,
 * expired or thrown away. The container itself stays open.
 */
class RecordStockLoss
{
    public const REASONS = [
        StockMovementReason::FillVariance,
        StockMovementReason::Moisture,
        StockMovementReason::Spillage,
        StockMovementReason::Sample,
        StockMovementReason::Expired,
        StockMovementReason::Discard,
    ];

    public function __construct(private InventoryLedger $ledger) {}

    /**
     * @throws DomainException when the reason is not a loss reason or the location is not internal
     */
    public function execute(
        Bag $bag,
        int|float|string $quantity,
        StockMovementReason $reason,
        ?CarbonInterface $occurredAt = null,
        ?LocationCode $from = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): StockDocument {
        if (! in_array($reason, self::REASONS, true)) {
            throw new DomainException("\"{$reason->value}\" ist kein Verlustgrund.");
        }

        if ($from !== null && ! in_array($from, [LocationCode::Warehouse, LocationCode::Quarantine], true)) {
            throw new DomainException('Verluste können nur aus Lager oder Quarantäne gebucht werden.');
        }

        return DB::transaction(function () use ($bag, $quantity, $reason, $occurredAt, $from, $actor, $actorSource, $note): StockDocument {
            $from ??= MoveBalances::positiveAt(LocationCode::Warehouse, ['bag_id' => $bag->id])->isNotEmpty()
                ? LocationCode::Warehouse
                : LocationCode::Quarantine;

            $document = $this->ledger->post(new StockDocumentDraft(
                type: StockDocumentType::Loss,
                occurredAt: $occurredAt ?? now(),
                lines: [new StockTransferLine(
                    itemId: $bag->lot->item_id,
                    quantity: $quantity,
                    fromLocationId: StockLocation::byCode($from)->id,
                    toLocationId: StockLocation::byCode(LocationCode::Scrap)->id,
                    lotId: $bag->lot_id,
                    bagId: $bag->id,
                )],
                reason: $reason,
                actor: $actor,
                actorSource: $actorSource,
                referenceType: $bag->getMorphClass(),
                referenceId: $bag->id,
                note: $note,
            ));

            // Legacy readers count waste in whole grams until they read the ledger.
            $bag->increment('trashed', (int) round(Thousandths::parse($quantity) / Thousandths::SCALE));

            return $document;
        });
    }
}

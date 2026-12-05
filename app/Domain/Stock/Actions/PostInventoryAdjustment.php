<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;

/**
 * Correct a container's stock (Bestandskorrektur): a positive delta books found
 * surplus, a negative one a shortage.
 */
class PostInventoryAdjustment
{
    public function __construct(private InventoryLedger $ledger) {}

    /**
     * @throws DomainException when the delta is zero or the location is not internal
     */
    public function execute(
        StockContainer $container,
        int|float|string $deltaQuantity,
        StockMovementReason $reason = StockMovementReason::InventoryCount,
        ?CarbonInterface $occurredAt = null,
        LocationCode $location = LocationCode::Warehouse,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): StockDocument {
        $delta = Thousandths::parse($deltaQuantity);

        if ($delta === 0) {
            throw new DomainException('Eine Bestandskorrektur braucht eine Menge ungleich null.');
        }

        if (! in_array($location, [LocationCode::Warehouse, LocationCode::Quarantine], true)) {
            throw new DomainException('Bestandskorrekturen sind nur in Lager oder Quarantäne möglich.');
        }

        $stock = StockLocation::byCode($location)->id;
        $adjustment = StockLocation::byCode(LocationCode::Adjustment)->id;

        return $this->ledger->post(new StockDocumentDraft(
            type: StockDocumentType::Adjustment,
            occurredAt: $occurredAt ?? now(),
            lines: [new StockTransferLine(
                itemId: $container->lot->item_id,
                quantity: Thousandths::format(abs($delta)),
                fromLocationId: $delta > 0 ? $adjustment : $stock,
                toLocationId: $delta > 0 ? $stock : $adjustment,
                lotId: $container->lot_id,
                containerId: $container->id,
            )],
            reason: $reason,
            actor: $actor,
            actorSource: $actorSource,
            referenceType: $container->getMorphClass(),
            referenceId: $container->id,
            note: $note,
        ));
    }
}

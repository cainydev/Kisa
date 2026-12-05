<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\PooledStock;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;

/**
 * Book part of a pooled item's warehouse stock as lost (Verlust Verpackung):
 * misprinted, damaged or thrown away.
 */
class RecordPooledStockLoss
{
    public function __construct(private InventoryLedger $ledger) {}

    /**
     * @throws DomainException when the item is not pooled or the reason is not a loss reason
     */
    public function execute(
        Item $item,
        int|float|string $quantity,
        StockMovementReason $reason,
        ?CarbonInterface $occurredAt = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): StockDocument {
        PooledStock::assertPooled($item);

        if (! in_array($reason, RecordStockLoss::REASONS, true)) {
            throw new DomainException("\"{$reason->value}\" ist kein Verlustgrund.");
        }

        return $this->ledger->post(new StockDocumentDraft(
            type: StockDocumentType::Loss,
            occurredAt: $occurredAt ?? now(),
            lines: [new StockTransferLine(
                itemId: $item->id,
                quantity: $quantity,
                fromLocationId: StockLocation::byCode(LocationCode::Warehouse)->id,
                toLocationId: StockLocation::byCode(LocationCode::Scrap)->id,
            )],
            reason: $reason,
            actor: $actor,
            actorSource: $actorSource,
            referenceType: $item->getMorphClass(),
            referenceId: $item->id,
            note: $note,
        ));
    }
}

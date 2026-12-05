<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\PooledStock;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;

/**
 * Receive a pooled item (Zugang Verpackung): pieces arrive from the supplier
 * straight into the warehouse, without a lot or container.
 */
class ReceivePooledStock
{
    public function __construct(private InventoryLedger $ledger) {}

    /**
     * @throws DomainException when the item is not pooled or the quantity is not positive
     */
    public function execute(
        Item $item,
        int|float|string $quantity,
        ?CarbonInterface $occurredAt = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): StockDocument {
        PooledStock::assertPooled($item);

        return $this->ledger->post(new StockDocumentDraft(
            type: StockDocumentType::Receipt,
            occurredAt: $occurredAt ?? now(),
            lines: [new StockTransferLine(
                itemId: $item->id,
                quantity: $quantity,
                fromLocationId: StockLocation::byCode(LocationCode::Supplier)->id,
                toLocationId: StockLocation::byCode(LocationCode::Warehouse)->id,
            )],
            actor: $actor,
            actorSource: $actorSource,
            referenceType: $item->getMorphClass(),
            referenceId: $item->id,
            note: $note,
        ));
    }
}

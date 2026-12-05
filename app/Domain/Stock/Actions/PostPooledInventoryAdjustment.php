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
use App\Domain\Stock\Support\Thousandths;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Set a pooled item's warehouse stock to what was counted (Bestandskorrektur
 * / Inventur): the difference is booked against the adjustment location.
 */
class PostPooledInventoryAdjustment
{
    public function __construct(private InventoryLedger $ledger) {}

    /**
     * @return StockDocument|null the correction, or null when the count matches the stock
     *
     * @throws DomainException when the item is not pooled or the count is negative
     */
    public function execute(
        Item $item,
        int|float|string $countedQuantity,
        StockMovementReason $reason = StockMovementReason::Stocktake,
        ?CarbonInterface $occurredAt = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): ?StockDocument {
        PooledStock::assertPooled($item);

        $counted = Thousandths::parse($countedQuantity);

        if ($counted < 0) {
            throw new DomainException('Der gezählte Bestand kann nicht negativ sein.');
        }

        return DB::transaction(function () use ($item, $counted, $reason, $occurredAt, $actor, $actorSource, $note): ?StockDocument {
            $delta = $counted - PooledStock::onHand($item, lock: true);

            if ($delta === 0) {
                return null;
            }

            $warehouse = StockLocation::byCode(LocationCode::Warehouse)->id;
            $adjustment = StockLocation::byCode(LocationCode::Adjustment)->id;

            return $this->ledger->post(new StockDocumentDraft(
                type: StockDocumentType::Adjustment,
                occurredAt: $occurredAt ?? now(),
                lines: [new StockTransferLine(
                    itemId: $item->id,
                    quantity: Thousandths::format(abs($delta)),
                    fromLocationId: $delta > 0 ? $adjustment : $warehouse,
                    toLocationId: $delta > 0 ? $warehouse : $adjustment,
                )],
                reason: $reason,
                actor: $actor,
                actorSource: $actorSource,
                referenceType: $item->getMorphClass(),
                referenceId: $item->id,
                note: $note,
            ));
        });
    }
}

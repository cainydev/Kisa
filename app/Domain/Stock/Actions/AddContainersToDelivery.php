<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Bag;
use App\Models\Delivery;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Receive containers into a delivery: each container joins its supplier lot
 * and the delivery posts one receipt. Goods land in the warehouse only when the
 * delivery is released and the lot is unrestricted; otherwise they wait in
 * quarantine.
 */
class AddContainersToDelivery
{
    public function __construct(private InventoryLedger $ledger) {}

    /**
     * @param  list<ReceivedContainerInput>  $bags
     * @return Collection<int, Bag>
     *
     * @throws DomainException when a container has no charge, no whole positive
     *                         quantity, or is not a received raw material
     */
    public function execute(
        Delivery $delivery,
        array $bags,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): Collection {
        if ($bags === []) {
            throw new DomainException('Es wurden keine Gebinde angegeben.');
        }

        foreach ($bags as $index => $input) {
            $number = $index + 1;
            $quantity = Thousandths::parse($input->quantity);

            if (trim($input->charge) === '') {
                throw new DomainException("Gebinde {$number}: Die Charge fehlt.");
            }

            if ($quantity <= 0 || $quantity % Thousandths::SCALE !== 0) {
                throw new DomainException("Gebinde {$number}: Die Gebindegröße muss eine positive ganze Zahl sein, nicht {$input->quantity}.");
            }
        }

        return DB::transaction(function () use ($delivery, $bags, $actor, $actorSource, $note): Collection {
            $released = $delivery->bioInspection()->isApproved();
            $warehouse = StockLocation::byCode(LocationCode::Warehouse);
            $quarantine = StockLocation::byCode(LocationCode::Quarantine);
            $supplier = StockLocation::byCode(LocationCode::Supplier);

            $created = collect();
            $lines = [];

            foreach ($bags as $input) {
                $item = Item::with('herb')->findOrFail($input->itemId);

                if ($item->type !== ItemType::RawMaterial || $item->herb === null) {
                    throw new DomainException("Item #{$item->id} ist kein Rohstoff und kann nicht als Gebinde eingehen.");
                }

                $lot = Lot::resolveFor(
                    itemId: $item->id,
                    supplierId: $delivery->supplier_id,
                    supplierLotNumber: $input->charge,
                    isOrganic: $input->bio,
                    defaultStatus: $released ? LotStatus::Unrestricted : LotStatus::QualityInspection,
                );

                $bag = Bag::create([
                    'lot_id' => $lot->id,
                    'delivery_id' => $delivery->id,
                    'herb_id' => $item->herb->id,
                    'charge' => trim($input->charge),
                    'size' => intdiv(Thousandths::parse($input->quantity), Thousandths::SCALE),
                    'bio' => $input->bio,
                    'specification' => $input->specification,
                    'bestbefore' => ($input->bestBefore ?? now()->addYears(2))->toDateString(),
                    'steamed' => $input->steamed?->toDateString(),
                    'trashed' => 0,
                ]);

                $destination = $released && $lot->status === LotStatus::Unrestricted ? $warehouse : $quarantine;

                $lines[] = new StockTransferLine(
                    itemId: $item->id,
                    quantity: $input->quantity,
                    fromLocationId: $supplier->id,
                    toLocationId: $destination->id,
                    lotId: $lot->id,
                    bagId: $bag->id,
                );
                $created->push($bag);
            }

            $this->ledger->post(new StockDocumentDraft(
                type: StockDocumentType::Receipt,
                occurredAt: $delivery->delivered_date,
                lines: $lines,
                actor: $actor,
                actorSource: $actorSource,
                referenceType: $delivery->getMorphClass(),
                referenceId: $delivery->id,
                note: $note,
            ));

            return $created;
        });
    }
}

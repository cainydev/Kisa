<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\DTOs\ReceivedBagInput;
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
use App\Models\Herb;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Receive sacks into a delivery: each sack joins its supplier lot and the
 * delivery posts one receipt. Goods land in the warehouse only when the
 * delivery is released and the lot is unrestricted; otherwise they wait in
 * quarantine.
 */
class AddContainersToDelivery
{
    public function __construct(private InventoryLedger $ledger) {}

    /**
     * @param  list<ReceivedBagInput>  $bags
     * @return Collection<int, Bag>
     *
     * @throws DomainException when a sack has no charge or no whole positive weight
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
            $grams = Thousandths::parse($input->sizeGrams);

            if (trim($input->charge) === '') {
                throw new DomainException("Gebinde {$number}: Die Charge fehlt.");
            }

            if ($grams <= 0 || $grams % Thousandths::SCALE !== 0) {
                throw new DomainException("Gebinde {$number}: Die Gebindegröße muss eine positive Zahl ganzer Gramm sein, nicht {$input->sizeGrams}.");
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
                $herb = Herb::findOrFail($input->herbId);
                $lot = Lot::resolveFor(
                    itemId: $herb->item_id,
                    supplierId: $delivery->supplier_id,
                    supplierLotNumber: $input->charge,
                    isOrganic: $input->bio,
                    defaultStatus: $released ? LotStatus::Unrestricted : LotStatus::QualityInspection,
                );

                $bag = Bag::create([
                    'lot_id' => $lot->id,
                    'delivery_id' => $delivery->id,
                    'herb_id' => $herb->id,
                    'charge' => trim($input->charge),
                    'size' => intdiv(Thousandths::parse($input->sizeGrams), Thousandths::SCALE),
                    'bio' => $input->bio,
                    'specification' => $input->specification,
                    'bestbefore' => ($input->bestBefore ?? now()->addYears(2))->toDateString(),
                    'steamed' => $input->steamed?->toDateString(),
                    'trashed' => 0,
                ]);

                $destination = $released && $lot->status === LotStatus::Unrestricted ? $warehouse : $quarantine;

                $lines[] = new StockTransferLine(
                    itemId: $herb->item_id,
                    quantity: $input->sizeGrams,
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

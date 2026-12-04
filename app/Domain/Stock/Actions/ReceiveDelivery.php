<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\ActorSource;
use App\Models\Delivery;
use App\Models\User;
use App\Services\Traceability\CertificateSnapshotter;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Record a delivery (Wareneingang): the delivery, its containers and their
 * receipt, and the supplier's organic certificate frozen onto it.
 */
class ReceiveDelivery
{
    public function __construct(
        private AddContainersToDelivery $addContainers,
        private CertificateSnapshotter $certificates,
    ) {}

    /**
     * @param  array<string, mixed>  $bioInspection
     * @param  list<ReceivedContainerInput>  $bags
     */
    public function execute(
        int $supplierId,
        CarbonInterface $deliveredDate,
        array $bioInspection,
        array $bags = [],
        ?int $recipientUserId = null,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
    ): Delivery {
        return DB::transaction(function () use ($supplierId, $deliveredDate, $bioInspection, $bags, $recipientUserId, $actor, $actorSource, $note): Delivery {
            $delivery = Delivery::create([
                'supplier_id' => $supplierId,
                'user_id' => $recipientUserId ?? $actor?->id,
                'delivered_date' => $deliveredDate->toDateString(),
                'bio_inspection' => $bioInspection,
            ]);

            if ($bags !== []) {
                $this->addContainers->execute($delivery, $bags, $actor, $actorSource, $note);
            }

            $this->certificates->snapshotFromSupplier($delivery);

            return $delivery->fresh(['bags', 'supplier']);
        });
    }
}

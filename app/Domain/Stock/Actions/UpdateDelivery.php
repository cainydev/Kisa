<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Stock\Enums\ActorSource;
use App\Models\Delivery;
use App\Models\User;
use App\Services\Traceability\CertificateSnapshotter;
use DomainException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Edit a delivery's header. Keeps the frozen certificate in step with the
 * supplier and date, and releases the goods when the inspection is approved.
 */
class UpdateDelivery
{
    private const EDITABLE = ['supplier_id', 'delivered_date', 'user_id', 'bio_inspection'];

    public function __construct(
        private CertificateSnapshotter $certificates,
        private ApproveDeliveryInspection $approveInspection,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws DomainException when the supplier changes after containers were received
     */
    public function execute(
        Delivery $delivery,
        array $attributes,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
    ): Delivery {
        return DB::transaction(function () use ($delivery, $attributes, $actor, $actorSource): Delivery {
            $delivery = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();

            $wasReleased = $delivery->bioInspection()->isApproved();
            $oldSupplierId = $delivery->supplier_id;
            $oldDate = $delivery->delivered_date?->toDateString();

            $delivery->fill(Arr::only($attributes, self::EDITABLE));

            if ((int) $delivery->supplier_id !== (int) $oldSupplierId && $delivery->bags()->withTrashed()->exists()) {
                throw new DomainException('Der Lieferant kann nicht geändert werden, nachdem bereits Gebinde erfasst wurden.');
            }

            $delivery->save();

            $moved = (int) $delivery->supplier_id !== (int) $oldSupplierId
                || $delivery->delivered_date?->toDateString() !== $oldDate;

            if ($moved) {
                $this->certificates->resnapshot($delivery);
            } elseif ($delivery->certificateSummary() === null) {
                $this->certificates->snapshotFromSupplier($delivery);
            }

            if (! $wasReleased && $delivery->bioInspection()->isApproved()) {
                $this->approveInspection->execute($delivery, $actor, $actorSource);
            }

            return $delivery->fresh();
        });
    }
}

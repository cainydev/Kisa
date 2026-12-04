<?php

namespace App\Filament\Resources\Deliveries\Pages;

use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\Enums\ActorSource;
use App\Filament\Resources\Deliveries\DeliveryResource;
use App\Models\Supplier;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class CreateDelivery extends CreateRecord
{
    protected static string $resource = DeliveryResource::class;

    /**
     * Record the delivery through ReceiveDelivery, which also freezes the
     * supplier's valid organic certificate onto it. A missing certificate is
     * expected for many deliveries and can be attached later by re-saving.
     * Sacks are added afterwards in the Positionen tab.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        return app(ReceiveDelivery::class)->execute(
            supplierId: (int) $data['supplier_id'],
            deliveredDate: Carbon::parse($data['delivered_date']),
            bioInspection: $data['bio_inspection'] ?? [],
            recipientUserId: isset($data['user_id']) ? (int) $data['user_id'] : null,
            actor: $actor instanceof User ? $actor : null,
            actorSource: ActorSource::Ui,
        );
    }

    /**
     * Whether the picked supplier + date lack a covering organic certificate.
     * Drives the "create anyway?" confirmation.
     */
    protected function lacksCoveringCertificate(): bool
    {
        $supplierId = $this->data['supplier_id'] ?? null;
        $date = $this->data['delivered_date'] ?? null;

        if (blank($supplierId) || blank($date)) {
            return false;
        }

        $certificate = Supplier::with('certificates')
            ->find($supplierId)
            ?->certificateForDate(Carbon::parse($date));

        return $certificate === null;
    }

    /**
     * Remove the actions from the bottom of the form.
     *
     * @return array|Action[]|ActionGroup[]
     */
    public function getFormActions(): array
    {
        return [];
    }

    /**
     * Add the actions to the header of the form. 'form' is
     * the default ID of the form.
     *
     * @return array|Action[]|ActionGroup[]
     */
    public function getHeaderActions(): array
    {
        return [
            $this->getCreateFormAction()
                ->formId('form')
                ->requiresConfirmation(fn (): bool => $this->lacksCoveringCertificate())
                ->modalHeading('Kein gültiges Zertifikat')
                ->modalDescription('Für den gewählten Lieferanten und das Lieferdatum ist kein gültiges Bio-Zertifikat hinterlegt. Die Lieferung wird ohne Zertifikats-Snapshot angelegt und kann später nachgetragen werden. Trotzdem anlegen?')
                ->modalSubmitActionLabel('Trotzdem anlegen'),
            $this->getCreateAnotherFormAction()->formId('form'),
            $this->getCancelFormAction()->formId('form'),
        ];
    }

    public function getFooter(): ?View
    {
        return view('filament.settings.DeliverySaveFirst');
    }
}

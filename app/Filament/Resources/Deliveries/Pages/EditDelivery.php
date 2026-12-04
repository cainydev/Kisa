<?php

namespace App\Filament\Resources\Deliveries\Pages;

use App\Domain\Stock\Actions\UpdateDelivery;
use App\Domain\Stock\Enums\ActorSource;
use App\Filament\Resources\Deliveries\DeliveryResource;
use App\Models\Delivery;
use App\Models\User;
use DomainException;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditDelivery extends EditRecord
{
    protected static string $resource = DeliveryResource::class;

    /**
     * Save through UpdateDelivery: it re-resolves the certificate when the
     * supplier or date changed, attaches one to a delivery that has none yet
     * (so re-saving picks up a certificate added later), and releases the
     * quarantined goods when the inspection is approved.
     *
     * @param  Delivery  $record
     * @param  array<string, mixed>  $data
     *
     * @throws Halt when the change is not allowed
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        try {
            return app(UpdateDelivery::class)->execute($record, $data, $actor instanceof User ? $actor : null, ActorSource::Ui);
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Lieferung nicht gespeichert')->body($e->getMessage())->send();

            throw new Halt;
        }
    }

    protected function afterSave(): void
    {
        $this->refreshFormData(['certificate_snapshot']);
    }

    /**
     * Remove the actions from the bottom of the form.
     *
     * @return array|Action[]|Actions\ActionGroup[]
     */
    public function getFormActions(): array
    {
        return [];
    }

    /**
     * @return array|Action[]|Actions\ActionGroup[]
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->getSaveFormAction()->formId('form'),
            $this->getCancelFormAction()->formId('form'),
            // Sacks are posted to the ledger; a delivery that has any is audit history.
            DeleteAction::make()
                ->hidden(fn (Delivery $record): bool => $record->bags()->withTrashed()->exists()),
        ];
    }
}

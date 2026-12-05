<?php

namespace App\Filament\Resources\Bottles\Pages;

use App\Domain\Production\Models\ProductionBatch;
use App\Filament\Resources\Bottles\BottleResource;
use App\Models\Bottle;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

/**
 * @property Bottle $record
 */
class EditBottle extends EditRecord
{
    protected static string $resource = BottleResource::class;

    /**
     * Run metadata and its draft positions save together or not at all.
     */
    protected ?bool $hasDatabaseTransactions = true;

    /**
     * Draft positions lifted out of the form data and synced after the run saves.
     *
     * @var array<array-key, array<string, mixed>>
     */
    protected array $positions = [];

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
     * Add the actions to the header of the form. 'form' is
     * the default ID of the form.
     *
     * @return array|Action[]|Actions\ActionGroup[]
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->getSaveFormAction()->formId('form'),
            Action::make('recipes')
                ->label('Zu den Rezepten')
                ->icon('heroicon-s-book-open')
                ->color('gray')
                ->url(fn (): string => BottleResource::getUrl('recipes', ['record' => $this->record])),
            $this->getCancelFormAction()->formId('form'),
            // Governed by the BottlePolicy: only runs whose batches are all drafts or cancelled.
            DeleteAction::make()
                ->using(function (Bottle $record): bool {
                    $record->batches()->get()->each(function (ProductionBatch $batch): void {
                        $batch->allocations()->get()->each->delete();
                        $batch->outputs()->get()->each->delete();
                        $batch->delete();
                    });

                    return $record->delete();
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['positions'] = BottleResource::positionsFormState($this->record);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->positions = $data['positions'] ?? [];
        unset($data['positions']);

        return $data;
    }

    protected function afterSave(): void
    {
        BottleResource::syncPositions($this->record, $this->positions);
        $this->fillForm();
    }
}

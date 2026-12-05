<?php

namespace App\Filament\Resources\Bottles\Pages;

use App\Filament\Resources\Bottles\BottleResource;
use App\Models\Bottle;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\CreateRecord;

/**
 * @property Bottle $record
 */
class CreateBottle extends CreateRecord
{
    protected static string $resource = BottleResource::class;

    /**
     * The run and its draft batches are saved together or not at all.
     */
    protected ?bool $hasDatabaseTransactions = true;

    /**
     * Positions taken out of the form data, booked once the run exists.
     *
     * @var array<array-key, array<string, mixed>>
     */
    protected array $positions = [];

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
            $this->getCreateFormAction()->formId('form'),
            $this->getCreateAnotherFormAction()->formId('form'),
            $this->getCancelFormAction()->formId('form'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->positions = $data['positions'] ?? [];
        unset($data['positions']);

        return $data;
    }

    protected function afterCreate(): void
    {
        BottleResource::syncPositions($this->record, $this->positions);
    }
}

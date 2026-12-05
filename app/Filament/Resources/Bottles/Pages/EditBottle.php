<?php

namespace App\Filament\Resources\Bottles\Pages;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Filament\Resources\Bottles\BottleResource;
use App\Models\Bottle;
use Filament\Actions;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBottle extends EditRecord
{
    protected static string $resource = BottleResource::class;

    /**
     * Remove the actions from the bottom of the form.
     *
     * @return array|Actions\Action[]|Actions\ActionGroup[]
     */
    public function getFormActions(): array
    {
        return [];
    }

    /**
     * Add the actions to the header of the form. 'form' is
     * the default ID of the form.
     *
     * @return array|Actions\Action[]|Actions\ActionGroup[]
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->getSaveFormAction()->formId('form'),
            $this->getCancelFormAction()->formId('form'),
            // A run with booked batches is audit history; draft batches go with the run.
            DeleteAction::make()
                ->hidden(fn (Bottle $record): bool => $record->batches()
                    ->whereIn('status', [BatchStatus::Posted->value, BatchStatus::Reversed->value])
                    ->exists())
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
}

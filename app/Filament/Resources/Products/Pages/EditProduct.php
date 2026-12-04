<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    /**
     * Recipe rows taken out of the form data, published after the product saves.
     *
     * @var array<array-key, array<string, mixed>>
     */
    protected array $recipeRows = [];

    protected function getHeaderActions(): array
    {
        return [
            // recipe_versions restrict deletes and variants carry sales and
            // bottling history, so only an empty draft may be deleted.
            DeleteAction::make()
                ->hidden(fn (Product $record): bool => $record->recipeVersions()->exists() || $record->variants()->exists()),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['recipeIngredients'] = ProductResource::recipeFormState($this->record);

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->recipeRows = $data['recipeIngredients'] ?? [];
        unset($data['recipeIngredients']);

        return $data;
    }

    protected function afterSave(): void
    {
        ProductResource::publishRecipe($this->record, $this->recipeRows);
    }
}

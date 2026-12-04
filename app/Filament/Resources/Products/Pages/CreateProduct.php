<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use Filament\Resources\Pages\CreateRecord;

class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    /**
     * Recipe rows taken out of the form data, published after the product exists.
     *
     * @var array<array-key, array<string, mixed>>
     */
    protected array $recipeRows = [];

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->recipeRows = $data['recipeIngredients'] ?? [];
        unset($data['recipeIngredients']);

        return $data;
    }

    protected function afterCreate(): void
    {
        ProductResource::publishRecipe($this->record, $this->recipeRows);
    }
}

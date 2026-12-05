<?php

namespace App\Filament\Resources\Items\Pages;

use App\Domain\Catalog\Models\Item;
use App\Filament\Resources\Items\ItemResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateItem extends CreateRecord
{
    protected static string $resource = ItemResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return Item::createRawMaterial($data['name'], $data['full_name'] ?? null, $data['default_supplier_id'] ?? null);
    }
}

<?php

namespace App\Filament\Resources\Items\Pages;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Models\Item;
use App\Filament\Resources\Items\ItemResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateItem extends CreateRecord
{
    protected static string $resource = ItemResource::class;

    /**
     * The type decides unit and tracking: raw materials in grams per lot and
     * container, packaging in pieces as one pooled balance.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $type = ItemType::tryFrom($data['type'] ?? '') ?? ItemType::RawMaterial;

        return $type === ItemType::Packaging
            ? Item::createPackaging($data['name'], $data['full_name'] ?? null, $data['default_supplier_id'] ?? null)
            : Item::createRawMaterial($data['name'], $data['full_name'] ?? null, $data['default_supplier_id'] ?? null);
    }
}

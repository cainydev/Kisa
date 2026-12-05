<?php

namespace App\Filament\Resources\Items\Pages;

use App\Domain\Catalog\Enums\ItemType;
use App\Filament\Resources\Items\ItemResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListItems extends ListRecords
{
    protected static string $resource = ItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /**
     * Raw materials first, so the familiar list is what opens.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'raw_materials' => Tab::make('Rohstoffe')
                ->icon('heroicon-m-cube-transparent')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('items.type', ItemType::RawMaterial->value)),
            'packaging' => Tab::make('Verpackung')
                ->icon('heroicon-m-archive-box')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('items.type', ItemType::Packaging->value)),
        ];
    }
}

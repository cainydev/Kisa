<?php

namespace App\Filament\Resources\Containers\Pages;

use App\Filament\Resources\Containers\ContainerResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListContainers extends ListRecords
{
    protected static string $resource = ContainerResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return 'Gebinde werden über eine Lieferung angelegt.';
    }
}

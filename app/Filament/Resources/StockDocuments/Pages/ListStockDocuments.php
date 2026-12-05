<?php

namespace App\Filament\Resources\StockDocuments\Pages;

use App\Filament\Resources\StockDocuments\StockDocumentResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListStockDocuments extends ListRecords
{
    protected static string $resource = StockDocumentResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return 'Alle Bestandsbuchungen, unveränderlich. Korrekturen erfolgen per Storno.';
    }
}

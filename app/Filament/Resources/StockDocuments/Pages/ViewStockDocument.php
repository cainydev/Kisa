<?php

namespace App\Filament\Resources\StockDocuments\Pages;

use App\Domain\Stock\Models\StockDocument;
use App\Filament\Resources\StockDocuments\StockDocumentResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

/**
 * @property StockDocument $record
 */
class ViewStockDocument extends ViewRecord
{
    protected static string $resource = StockDocumentResource::class;

    public function getTitle(): string|Htmlable
    {
        return "Beleg {$this->record->document_number}";
    }

    protected function resolveRecord(int|string $key): StockDocument
    {
        return StockDocument::query()
            ->with(['actor:id,name', 'reference', 'reversedDocument', 'reversalDocument', 'entries' => fn ($query) => $query->orderBy('id'), 'entries.item', 'entries.location', 'entries.lot'])
            ->findOrFail($key);
    }
}

<?php

namespace App\Filament\Resources\StockDocuments\RelationManagers;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Filament\Resources\StockDocuments\StockDocumentResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontFamily;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Buchungen: the ledger movements of one container or item at the internal
 * locations (warehouse, quarantine), newest first. Read-only: stock changes
 * only through the page's booking actions.
 *
 * Items are scoped by query rather than an Item relation, so the catalog
 * model keeps no dependency on the stock module.
 */
class LedgerEntriesRelationManager extends RelationManager
{
    protected static string $relationship = 'ledgerEntries';

    protected static ?string $title = 'Buchungen';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-book-open';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof StockContainer
            || ($ownerRecord instanceof Item && ($ownerRecord->isRawMaterial() || $ownerRecord->isPackaging()));
    }

    /**
     * A container's own relation; for an item, the same HasMany built here.
     */
    public function getRelationship(): Relation|Builder
    {
        $owner = $this->getOwnerRecord();

        return $owner instanceof StockContainer
            ? $owner->ledgerEntries()
            : new HasMany(StockLedgerEntry::query(), $owner, 'stock_ledger_entries.item_id', 'id');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->entriesQuery())
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByDesc('stock_ledger_entries.occurred_at')
                ->orderByDesc('stock_ledger_entries.id'))
            ->recordUrl(fn (StockLedgerEntry $record): string => StockDocumentResource::getUrl('view', ['record' => $record->stock_document_id]))
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('Datum')
                    ->dateTime('d.m.Y H:i')
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('document.document_number')
                    ->label('Beleg')
                    ->fontFamily(FontFamily::Mono)
                    ->color('primary'),
                TextColumn::make('document.type')
                    ->label('Art')
                    ->badge()
                    ->formatStateUsing(fn (StockDocumentType $state): string => $state->label())
                    ->color(fn (StockDocumentType $state): string => $state->color())
                    ->description(fn (StockLedgerEntry $record): string => $record->location->name),
                TextColumn::make('document.reason')
                    ->label('Grund')
                    ->formatStateUsing(fn (?StockMovementReason $state): ?string => $state?->label())
                    ->placeholder('—'),
                TextColumn::make('quantity')
                    ->label('Menge')
                    ->alignEnd()
                    ->weight('medium')
                    ->extraAttributes(['class' => 'tabular-nums whitespace-nowrap'])
                    ->formatStateUsing(fn ($state, StockLedgerEntry $record): string => $record->item->formatQuantity((float) $state, signed: true))
                    ->color(fn ($state): string => (float) $state >= 0 ? 'success' : 'warning'),
                TextColumn::make('document.actor.name')
                    ->label('Von')
                    ->placeholder('System')
                    ->description(fn (StockLedgerEntry $record): string => $record->document->actor_source->label()),
                TextColumn::make('document.note')
                    ->label('Notiz')
                    ->placeholder('—')
                    ->limit(40)
                    ->tooltip(fn (StockLedgerEntry $record): ?string => $record->document->note),
            ])
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->emptyStateHeading('Noch keine Buchungen')
            ->emptyStateIcon('heroicon-o-book-open');
    }

    protected function entriesQuery(): Builder
    {
        return $this->getRelationship()->getQuery()
            ->select('stock_ledger_entries.*')
            ->with(['item', 'location', 'document.actor:id,name'])
            ->whereHas('location', fn (Builder $location) => $location->where('type', LocationType::Internal->value));
    }
}

<?php

namespace App\Filament\Resources\StockDocuments;

use App\Domain\Catalog\Models\Item;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Domain\Stock\Support\Thousandths;
use App\Enums\NavigationGroup;
use App\Filament\Resources\Bottles\BottleResource;
use App\Filament\Resources\Containers\ContainerResource;
use App\Filament\Resources\Deliveries\DeliveryResource;
use App\Filament\Resources\Items\ItemResource;
use App\Filament\Resources\StockDocuments\Pages\ListStockDocuments;
use App\Filament\Resources\StockDocuments\Pages\ViewStockDocument;
use App\Models\Delivery;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontFamily;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Buchungsjournal: every posted stock document, read-only. Documents are
 * immutable (StockDocumentPolicy); a mistake is corrected by a reversal, never
 * by editing, so this resource offers nothing but reading.
 */
class StockDocumentResource extends Resource
{
    protected static ?string $model = StockDocument::class;

    protected static ?string $slug = 'stock-documents';

    protected static ?string $modelLabel = 'Beleg';

    protected static ?string $pluralModelLabel = 'Belege';

    protected static ?string $navigationLabel = 'Buchungsjournal';

    protected static ?string $recordTitleAttribute = 'document_number';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::System;

    protected static ?int $navigationSort = 50;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['actor:id,name', 'entries.item', 'entries.location']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('document_number')
                    ->label('Beleg')
                    ->badge()
                    ->color('gray')
                    ->fontFamily(FontFamily::Mono)
                    ->copyable()
                    ->searchable(),
                TextColumn::make('occurred_at')
                    ->label('Datum')
                    ->dateTime('d.m.Y H:i')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('type')
                    ->label('Art')
                    ->badge()
                    ->formatStateUsing(fn (StockDocumentType $state): string => $state->label())
                    ->color(fn (StockDocumentType $state): string => $state->color()),
                TextColumn::make('reason')
                    ->label('Grund')
                    ->formatStateUsing(fn (?StockMovementReason $state): ?string => $state?->label())
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('summary')
                    ->label('Artikel')
                    ->state(fn (StockDocument $record): string => static::summary($record)['items'])
                    ->description(fn (StockDocument $record): ?string => static::summary($record)['quantity'])
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->wrap(),
                TextColumn::make('actor.name')
                    ->label('Von')
                    ->placeholder('System')
                    ->description(fn (StockDocument $record): string => $record->actor_source->label()),
                TextColumn::make('note')
                    ->label('Notiz')
                    ->placeholder('—')
                    ->limit(40)
                    ->tooltip(fn (StockDocument $record): ?string => $record->note)
                    ->searchable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Art')
                    ->options(StockDocumentType::options()),
                SelectFilter::make('reason')
                    ->label('Grund')
                    ->options(StockMovementReason::allOptions()),
                SelectFilter::make('actor_source')
                    ->label('Quelle')
                    ->options(ActorSource::options()),
                SelectFilter::make('item')
                    ->label('Artikel')
                    ->searchable()
                    ->options(fn (): array => Item::query()->stockable()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['value'] ?? null),
                        fn (Builder $query) => $query->whereHas('entries', fn (Builder $entries) => $entries->where('item_id', $data['value'])),
                    )),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label('Von'),
                        DatePicker::make('to')->label('Bis'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(filled($data['from'] ?? null), fn (Builder $query) => $query->whereDate('occurred_at', '>=', $data['from']))
                        ->when(filled($data['to'] ?? null), fn (Builder $query) => $query->whereDate('occurred_at', '<=', $data['to'])))
                    ->indicateUsing(fn (array $data): ?string => filled($data['from'] ?? null) || filled($data['to'] ?? null)
                        ? 'Zeitraum: '.($data['from'] ?? '…').' – '.($data['to'] ?? '…')
                        : null)
                    ->columnSpan(2),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(6)
            ->deferFilters(false)
            ->recordUrl(fn (StockDocument $record): string => static::getUrl('view', ['record' => $record]))
            ->recordActions([
                ViewAction::make()->label('Ansehen'),
            ])
            ->toolbarActions([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Beleg')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(['default' => 2, 'lg' => 4])->schema([
                            TextEntry::make('document_number')
                                ->label('Belegnummer')
                                ->badge()
                                ->color('gray')
                                ->fontFamily(FontFamily::Mono)
                                ->copyable(),
                            TextEntry::make('type')
                                ->label('Art')
                                ->badge()
                                ->formatStateUsing(fn (StockDocumentType $state): string => $state->label())
                                ->color(fn (StockDocumentType $state): string => $state->color()),
                            TextEntry::make('reason')
                                ->label('Grund')
                                ->formatStateUsing(fn (?StockMovementReason $state): ?string => $state?->label())
                                ->placeholder('—'),
                            TextEntry::make('occurred_at')
                                ->label('Zeitpunkt')
                                ->dateTime('d.m.Y H:i'),
                            TextEntry::make('actor.name')
                                ->label('Gebucht von')
                                ->placeholder('System'),
                            TextEntry::make('actor_source')
                                ->label('Quelle')
                                ->badge()
                                ->formatStateUsing(fn (ActorSource $state): string => $state->label())
                                ->color(fn (ActorSource $state): string => $state->color()),
                            TextEntry::make('posted_at')
                                ->label('Gebucht am')
                                ->dateTime('d.m.Y H:i'),
                            TextEntry::make('reference')
                                ->label('Bezug')
                                ->state(fn (StockDocument $record): ?string => static::referenceLabel($record))
                                ->url(fn (StockDocument $record): ?string => static::referenceUrl($record))
                                ->color(fn (StockDocument $record): ?string => static::referenceUrl($record) !== null ? 'primary' : null)
                                ->placeholder('—'),
                            TextEntry::make('reversedDocument.document_number')
                                ->label('Storniert Beleg')
                                ->fontFamily(FontFamily::Mono)
                                ->url(fn (StockDocument $record): ?string => $record->reverses_document_id !== null
                                    ? static::getUrl('view', ['record' => $record->reverses_document_id])
                                    : null)
                                ->color('primary')
                                ->visible(fn (StockDocument $record): bool => $record->reverses_document_id !== null),
                            TextEntry::make('reversalDocument.document_number')
                                ->label('Storniert durch')
                                ->fontFamily(FontFamily::Mono)
                                ->badge()
                                ->color('danger')
                                ->url(fn (StockDocument $record): ?string => $record->reversalDocument !== null
                                    ? static::getUrl('view', ['record' => $record->reversalDocument])
                                    : null)
                                ->visible(fn (StockDocument $record): bool => $record->reversalDocument !== null),
                            TextEntry::make('note')
                                ->label('Notiz')
                                ->placeholder('—')
                                ->columnSpanFull(),
                        ]),
                    ]),
                Section::make('Buchungszeilen')
                    ->description('Doppelte Buchführung: jede Zeile bucht aus einem Ort aus und in einen anderen ein, der Beleg ergibt in Summe null.')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('entries')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Ort'),
                                TableColumn::make('Artikel'),
                                TableColumn::make('Charge'),
                                TableColumn::make('Gebinde'),
                                TableColumn::make('Menge')->alignment(Alignment::End),
                            ])
                            ->schema([
                                TextEntry::make('location.name'),
                                TextEntry::make('item.name'),
                                TextEntry::make('lot.supplier_lot_number')->placeholder('—'),
                                TextEntry::make('container_id')
                                    ->formatStateUsing(fn (?int $state): ?string => $state !== null ? "#{$state}" : null)
                                    ->url(fn (StockLedgerEntry $record): ?string => $record->container_id !== null
                                        ? ContainerResource::getUrl('edit', ['record' => $record->container_id])
                                        : null)
                                    ->color('primary')
                                    ->placeholder('—'),
                                TextEntry::make('quantity')
                                    ->alignEnd()
                                    ->extraAttributes(['class' => 'tabular-nums'])
                                    ->formatStateUsing(fn ($state, StockLedgerEntry $record): string => $record->item->formatQuantity((float) $state, signed: true))
                                    ->color(fn ($state): string => (float) $state >= 0 ? 'success' : 'danger'),
                            ]),
                    ]),
            ]);
    }

    /**
     * The items a document moved and its net change of internal stock, from
     * the eager-loaded entries. A pure relocation (net zero) shows what moved.
     *
     * @return array{items: string, quantity: ?string}
     */
    public static function summary(StockDocument $document): array
    {
        $internal = $document->entries->filter(fn (StockLedgerEntry $entry): bool => $entry->location->isInternal());
        $byItem = $internal->groupBy('item_id');
        $names = $byItem->map(fn ($entries) => $entries->first()->item->displayName())->values();

        if ($byItem->isEmpty()) {
            return ['items' => '—', 'quantity' => null];
        }

        $items = $names->take(2)->implode(', ').($names->count() > 2 ? ' +'.($names->count() - 2) : '');

        if ($byItem->count() > 1) {
            return ['items' => $items, 'quantity' => "{$byItem->count()} Artikel"];
        }

        $entries = $byItem->first();
        $item = $entries->first()->item;
        $net = $entries->sum(fn (StockLedgerEntry $entry): int => Thousandths::parse($entry->getRawOriginal('quantity')));
        $moved = $entries->sum(fn (StockLedgerEntry $entry): int => max(Thousandths::parse($entry->getRawOriginal('quantity')), 0));

        return [
            'items' => $items,
            'quantity' => $net === 0
                ? $item->formatQuantity($moved / Thousandths::SCALE).' umgebucht'
                : $item->formatQuantity($net / Thousandths::SCALE, signed: true),
        ];
    }

    /**
     * A readable name for what the document refers to.
     */
    public static function referenceLabel(StockDocument $document): ?string
    {
        $reference = $document->reference;

        return match (true) {
            $reference instanceof StockContainer => "Gebinde #{$reference->id} · Charge {$reference->charge}",
            $reference instanceof Delivery => "Lieferung #{$reference->id}",
            $reference instanceof ProductionBatch => "Ansatz #{$reference->id}".(filled($reference->printed_lot_number) ? " · Charge {$reference->printed_lot_number}" : ''),
            $reference instanceof Item => $reference->displayName(),
            $reference instanceof Lot => "Charge {$reference->supplier_lot_number}",
            default => null,
        };
    }

    /**
     * Where the referenced record lives in the panel, when it has a page.
     */
    public static function referenceUrl(StockDocument $document): ?string
    {
        $reference = $document->reference;

        return match (true) {
            $reference instanceof StockContainer => ContainerResource::getUrl('edit', ['record' => $reference]),
            $reference instanceof Delivery => DeliveryResource::getUrl('edit', ['record' => $reference]),
            $reference instanceof ProductionBatch => BottleResource::getUrl('recipes', ['record' => $reference->bottle_id]),
            $reference instanceof Item => ItemResource::getUrl('edit', ['record' => $reference]),
            default => null,
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockDocuments::route('/'),
            'view' => ViewStockDocument::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }
}

<?php

namespace App\Filament\Resources\Items;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Enums\NavigationGroup;
use App\Filament\Resources\Items\Pages\CreateItem;
use App\Filament\Resources\Items\Pages\EditItem;
use App\Filament\Resources\Items\Pages\ListItems;
use App\Filament\Resources\StockDocuments\RelationManagers\LedgerEntriesRelationManager;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;
use UnitEnum;

/**
 * Rohstoffe & Verpackung: the catalog of everything our ledger stocks, with
 * live stock, default supplier, open containers and how many recipes or
 * variants use each item. Raw materials and packaging sit on their own tabs;
 * raw materials stay the default so the daily view is unchanged.
 */
class ItemResource extends Resource
{
    protected static ?string $model = Item::class;

    protected static ?string $slug = 'items';

    protected static ?string $modelLabel = 'Artikel';

    protected static ?string $pluralModelLabel = 'Artikel';

    protected static ?string $navigationLabel = 'Rohstoffe';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Stock;

    protected static ?int $navigationSort = 20;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCubeTransparent;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->stockable()
            ->with('defaultSupplier')
            ->addSelect(['on_hand' => StockQuery::itemOnHandSubquery('items.id')])
            ->addSelect(['open_containers_count' => StockContainer::query()
                ->selectRaw('COUNT(*)')
                ->whereColumn('stock_containers.item_id', 'items.id')
                ->where('status', ContainerStatus::Open->value)])
            ->withCount([
                'recipeLines as active_recipes_count' => fn (Builder $query) => $query->whereHas('recipeVersion', fn (Builder $version) => $version->whereNull('superseded_at')),
                'packagingLines as packaging_variants_count',
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('type')
                    ->label('Art')
                    ->options([
                        ItemType::RawMaterial->value => 'Rohstoff (g)',
                        ItemType::Packaging->value => 'Verpackung (Stk.)',
                    ])
                    ->default(ItemType::RawMaterial->value)
                    ->helperText('Rohstoffe werden pro Charge und Gebinde in Gramm geführt, Verpackung als Sammelbestand in Stück.')
                    ->required()
                    ->visibleOn('create'),
                TextInput::make('name')
                    ->label('Bezeichnung')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                TextInput::make('full_name')
                    ->label('Vollständige Bezeichnung')
                    ->maxLength(255),
                Select::make('default_supplier_id')
                    ->label('Standardlieferant')
                    ->relationship('defaultSupplier', 'shortname')
                    ->searchable()
                    ->preload(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Bezeichnung')
                    ->description(fn (Item $record): ?string => $record->full_name !== $record->name ? $record->full_name : null)
                    ->searchable(['name', 'full_name'])
                    ->sortable(),
                TextColumn::make('on_hand')
                    ->label('Bestand')
                    ->formatStateUsing(fn ($state, Item $record): string => static::formatStock($record, (float) $state))
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('open_containers_count')
                    ->label('Offene Gebinde')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->alignEnd()
                    ->visible(fn ($livewire): bool => ($livewire->activeTab ?? null) !== 'packaging')
                    ->sortable(),
                TextColumn::make('active_recipes_count')
                    ->label('In Rezepten')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->alignEnd()
                    ->visible(fn ($livewire): bool => ($livewire->activeTab ?? null) !== 'packaging')
                    ->sortable(),
                TextColumn::make('packaging_variants_count')
                    ->label('In Varianten')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->alignEnd()
                    ->visible(fn ($livewire): bool => ($livewire->activeTab ?? null) === 'packaging')
                    ->sortable(),
                TextColumn::make('defaultSupplier.shortname')
                    ->label('Standardlieferant')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('defaultSupplier')
                    ->label('Standardlieferant')
                    ->relationship('defaultSupplier', 'shortname')
                    ->searchable()
                    ->preload(),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->emptyStateActions([
                CreateAction::make(),
            ]);
    }

    /**
     * Grams as kilograms (as before), pieces as whole pieces.
     */
    public static function formatStock(Item $item, float $quantity): string
    {
        return $item->base_unit === UnitOfMeasure::Piece
            ? $item->formatQuantity($quantity)
            : Number::kilos($quantity, 2);
    }

    public static function getRelations(): array
    {
        return [
            LedgerEntriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListItems::route('/'),
            'create' => CreateItem::route('/create'),
            'edit' => EditItem::route('/{record}/edit'),
        ];
    }
}

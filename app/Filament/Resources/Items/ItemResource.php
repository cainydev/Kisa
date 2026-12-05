<?php

namespace App\Filament\Resources\Items;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Enums\NavigationGroup;
use App\Filament\Resources\Items\Pages\CreateItem;
use App\Filament\Resources\Items\Pages\EditItem;
use App\Filament\Resources\Items\Pages\ListItems;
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
 * Rohstoffe: the raw-material catalog with live ledger stock, default
 * supplier, open containers and how many recipes use each material.
 */
class ItemResource extends Resource
{
    protected static ?string $model = Item::class;

    protected static ?string $slug = 'items';

    protected static ?string $modelLabel = 'Rohstoff';

    protected static ?string $pluralModelLabel = 'Rohstoffe';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Stock;

    protected static ?int $navigationSort = 10;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCubeTransparent;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->rawMaterials()
            ->with('defaultSupplier')
            ->addSelect(['on_hand' => StockQuery::itemOnHandSubquery('items.id')])
            ->addSelect(['open_containers_count' => StockContainer::query()
                ->selectRaw('COUNT(*)')
                ->whereColumn('stock_containers.item_id', 'items.id')
                ->where('status', ContainerStatus::Open->value)])
            ->withCount([
                'recipeLines as active_recipes_count' => fn (Builder $query) => $query->whereHas('recipeVersion', fn (Builder $version) => $version->whereNull('superseded_at')),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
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
                    ->formatStateUsing(fn ($state): string => Number::kilos((float) $state, 2))
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('open_containers_count')
                    ->label('Offene Gebinde')
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('active_recipes_count')
                    ->label('In Rezepten')
                    ->alignEnd()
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

    public static function getPages(): array
    {
        return [
            'index' => ListItems::route('/'),
            'create' => CreateItem::route('/create'),
            'edit' => EditItem::route('/{record}/edit'),
        ];
    }
}

<?php

namespace App\Filament\Resources\Bottles;

use App\Domain\Catalog\Models\Item;
use App\Domain\Production\Actions\SyncDraftBatches;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Models\StockContainer;
use App\Enums\NavigationGroup;
use App\Filament\Resources\Bottles\Pages\CreateBottle;
use App\Filament\Resources\Bottles\Pages\EditBottle;
use App\Filament\Resources\Bottles\Pages\ListBottles;
use App\Filament\Resources\Bottles\Pages\Recipes;
use App\Filament\Resources\Bottles\RelationManagers\BatchesRelationManager;
use App\Models\Bottle;
use App\Models\Product;
use App\Models\Variant;
use DomainException;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

use function auth;
use function now;

class BottleResource extends Resource
{
    protected static ?string $model = Bottle::class;

    protected static ?string $modelLabel = 'Abfüllung';

    protected static ?string $pluralModelLabel = 'Abfüllungen';

    protected static ?string $recordTitleAttribute = 'date';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroup::Stock;

    protected static ?int $navigationSort = 10;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox';

    public static function getGloballySearchableAttributes(): array
    {
        return ['date', 'description', 'note', 'id'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            'Anzahl' => $record->batches()->count(),
            'Positionen' => $record->displayDescription(),
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return "Abfüllung {$record->date}";
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('user_id')
                    ->label('Abfüller')
                    ->required()
                    ->relationship('user', 'name')
                    ->default(auth()->id()),
                DatePicker::make('date')
                    ->label('Abfülldatum')
                    ->required()
                    ->default(now()->format('Y-m-d')),
                Repeater::make('positions')
                    ->label(fn (string $operation): string => $operation === 'edit' ? 'Offene Positionen (Entwurf)' : 'Positionen')
                    ->helperText('Varianten desselben Produkts werden automatisch gemeinsam gemischt.')
                    ->table([
                        TableColumn::make('Variante'),
                        TableColumn::make('Anzahl')->width('9rem'),
                    ])
                    ->schema([
                        Select::make('variant_id')
                            ->label('Variante')
                            ->options(fn (): array => static::variantOptions())
                            ->searchable()
                            ->required()
                            ->distinct()
                            ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                        TextInput::make('quantity')
                            ->label('Anzahl')
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required()
                            ->extraInputAttributes(['class' => 'tabular-nums']),
                    ])
                    ->defaultItems(fn (string $operation): int => $operation === 'create' ? 1 : 0)
                    ->reorderable(false)
                    ->addActionLabel('Position hinzufügen')
                    ->columnSpanFull(),
            ])->columns();
    }

    /**
     * Every variant, grouped by product: [product => [variant id => "Product 100 g"]].
     *
     * @return array<string, array<int, string>>
     */
    public static function variantOptions(): array
    {
        return Variant::query()->with('product:id,name')->get()
            ->sortBy(fn (Variant $variant): string => ($variant->product?->name ?? '').' '.str_pad((string) $variant->size, 6, '0', STR_PAD_LEFT))
            ->groupBy(fn (Variant $variant): string => $variant->product?->name ?? 'Ohne Produkt')
            ->map(fn ($variants): array => $variants->mapWithKeys(fn (Variant $variant): array => [$variant->id => "{$variant->product?->name} {$variant->size} g"])->all())
            ->all();
    }

    /**
     * Form state for a run's draft positions, one row per output.
     *
     * @return list<array{variant_id: int, quantity: int}>
     */
    public static function positionsFormState(Bottle $run): array
    {
        return $run->batches()
            ->where('status', BatchStatus::Draft->value)
            ->with('outputs')
            ->orderBy('id')
            ->get()
            ->flatMap(fn (ProductionBatch $batch) => $batch->outputs)
            ->map(fn (BatchOutput $output): array => ['variant_id' => $output->variant_id, 'quantity' => $output->quantity])
            ->values()
            ->all();
    }

    /**
     * Book the form's positions as the run's draft batches. A refusal is
     * shown as a notification and rolls the whole save back.
     *
     * @param  array<array-key, array<string, mixed>>  $rows
     *
     * @throws Halt
     */
    public static function syncPositions(Bottle $run, array $rows): void
    {
        try {
            app(SyncDraftBatches::class)->execute($run, collect($rows)
                ->filter(fn (array $row): bool => filled($row['variant_id'] ?? null))
                ->map(fn (array $row): BatchOutputInput => new BatchOutputInput((int) $row['variant_id'], (int) ($row['quantity'] ?? 0)))
                ->values()
                ->all());
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Positionen nicht gespeichert')->body($e->getMessage())->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }

        $run->refreshDescription();
    }

    /**
     * @throws Exception
     */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['batches.outputs', 'batches.product']))
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('description')
                    ->label('Positionen')
                    ->state(fn (Bottle $record): ?string => $record->displayDescription())
                    ->placeholder('—')
                    ->wrap()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $query) => $query
                        ->where('description', 'like', "%{$search}%")
                        ->orWhereHas('batches.product', fn (Builder $product) => $product->where('name', 'like', "%{$search}%")))),
                IconColumn::make('posted')
                    ->label('Alle gebucht')
                    ->boolean()
                    ->getStateUsing(fn (Bottle $record): bool => $record->batches->every(fn (ProductionBatch $batch): bool => ! $batch->status->isMutable())),
                IconColumn::make('uploaded')
                    ->label('Alle hochgeladen')
                    ->boolean()
                    ->getStateUsing(fn (Bottle $record): bool => $record->finished()),
            ])
            ->filters([
                SelectFilter::make('product')
                    ->label('Enthält Produkt')
                    ->options(Product::pluck('name', 'id'))
                    ->searchable()
                    ->query(function ($query, $state) {
                        if ($state === null || $state['value'] == null) {
                            return;
                        }
                        $query->whereHas('batches', fn ($q) => $q->where('product_id', $state));
                    }),
                SelectFilter::make('variant')
                    ->label('Enthält Variante')
                    ->options(Variant::all()->mapWithKeys(function (Variant $variant) {
                        return [$variant->id => "{$variant->product->name} {$variant->size}g"];
                    }))
                    ->searchable()
                    ->query(function ($query, $state) {
                        if ($state === null || $state['value'] == null) {
                            return;
                        }
                        $query->whereHas('batches.outputs', fn ($q) => $q->where('variant_id', $state));
                    }),
                SelectFilter::make('item')
                    ->label('Rohstoff in Rezept')
                    ->options(fn (): array => Item::query()->rawMaterials()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->query(function ($query, $state) {
                        if ($state === null || $state['value'] == null) {
                            return;
                        }
                        $query->whereHas('batches.recipeVersion.lines', fn ($q) => $q->where('item_id', $state));
                    }),
                SelectFilter::make('container')
                    ->label('Gebinde zugewiesen')
                    ->getSearchResultsUsing(fn (string $search): array => StockContainer::query()->with('item')
                        ->where('charge', 'like', "%{$search}%")
                        ->limit(50)
                        ->get()
                        ->mapWithKeys(fn (StockContainer $container): array => [$container->id => $container->label()])
                        ->all())
                    ->searchable()
                    ->query(function ($query, $state) {
                        if ($state === null || $state['value'] == null) {
                            return;
                        }
                        $query->whereHas('batches.allocations', fn ($q) => $q->where('container_id', $state));
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(4)
            ->deferFilters(false)
            ->recordActions([
                EditAction::make(),
                Action::make('recipes')
                    ->label('Rezepte')
                    ->color('gray')
                    ->button()
                    ->icon('heroicon-o-clipboard-document-list')
                    ->url(fn (Bottle $record) => route('filament.admin.resources.bottles.recipes', $record->id)),
            ])
            ->defaultGroup(
                Group::make('date')
                    ->label('')
                    ->getTitleFromRecordUsing(function (Bottle $bottle) {
                        if ($bottle->date->isToday()) {
                            return 'Heute';
                        } elseif ($bottle->date->isYesterday()) {
                            return 'Gestern';
                        } else {
                            return $bottle->date->format('d.m.Y');
                        }
                    })
                    ->orderQueryUsing(fn (Builder $query) => $query->orderBy('date', 'desc'))
            );
    }

    public static function getRelations(): array
    {
        return [
            BatchesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBottles::route('/'),
            'create' => CreateBottle::route('/create'),
            'edit' => EditBottle::route('/{record}/edit'),
            'recipes' => Recipes::route('/{record}/recipes'),
        ];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return "Abfüllung {$record->date->format('d.m.Y')}";
    }
}

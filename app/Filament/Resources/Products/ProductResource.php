<?php

namespace App\Filament\Resources\Products;

use App\Domain\Catalog\Actions\PublishRecipeVersion;
use App\Domain\Catalog\DTOs\RecipeLineInput;
use App\Domain\Catalog\Models\RecipeLine;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Herb;
use App\Models\Product;
use App\Models\RecipeIngredient;
use App\Models\User;
use App\Tables\Columns\VariantColumn;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Validation\ValidationException;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $modelLabel = 'Endprodukt';

    protected static ?string $pluralModelLabel = 'Endprodukte';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|\UnitEnum|null $navigationGroup = 'Produkte';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make()->tabs([
                    Tab::make('Allgemein')->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->default('Unbenanntes Produkt'),
                        TagsInput::make('synonyms')
                            ->label('Synonyme / alternative Namen')
                            ->helperText('Werden für die Suche genutzt, erscheinen aber nirgendwo auf Etiketten oder im Shop.')
                            ->placeholder('Begriff hinzufügen…'),
                        Select::make('product_type_id')
                            ->relationship('type', 'name')
                            ->label('Produktgruppe')
                            ->required(),
                        Toggle::make('exclude_from_statistics')
                            ->label('Von Statistiken ausschließen')
                            ->disabled(fn (?Product $record) => $record?->type?->exclude_from_statistics)
                            ->formatStateUsing(fn (?Product $record, mixed $state) => $record?->type->exclude_from_statistics ?: $state)
                            ->beforeStateDehydrated(fn (?Product $record, mixed $state) => $record?->type->exclude_from_statistics ? $record?->exclude_from_statistics : $state)
                            ->hint(fn (?Product $record) => $record?->type->exclude_from_statistics ? "Die ganze Produktgruppe '{$record?->type->name}' ist von den Statistiken ausgeschlossen." : false)
                            ->hintIcon(fn (?Product $record) => $record?->type->exclude_from_statistics ? 'heroicon-o-exclamation-triangle' : null)
                            ->required(),
                    ]),
                    Tab::make('Varianten')->schema([
                        Repeater::make('variants')
                            ->addActionLabel('Neue Variante')
                            ->hiddenLabel()
                            ->itemLabel(function (array $state): string {
                                if ($state['size'] !== null) {
                                    return "{$state['size']}g Variante";
                                }

                                return 'Neue Variante';
                            })
                            ->relationship()
                            ->schema([
                                Flex::make([
                                    TextInput::make('sku')
                                        ->label('SKU')
                                        ->dehydrateStateUsing(fn ($state) => str($state)->toString())
                                        ->required(),
                                    TextInput::make('size')
                                        ->numeric()
                                        ->live()
                                        ->suffix('g')
                                        ->required(),
                                ]),
                            ]),
                    ]),
                    Tab::make('Rezept')->schema([
                        TextInput::make('sum')
                            ->label('Gesamt %')
                            ->readOnly()
                            ->disabled()
                            ->maxWidth('xs')
                            ->prefixIcon(fn ($state) => round($state, 1) === 100.0 ? 'heroicon-s-check' : 'heroicon-s-x-mark')
                            ->prefixIconColor(fn ($state) => round($state, 1) === 100.0 ? 'success' : 'danger'),
                        Repeater::make('recipeIngredients')
                            ->addActionLabel('Neue Zutat')
                            ->rule(fn (?Product $record): Closure => static::recipeRule($record))
                            ->live()
                            ->hiddenLabel()
                            ->schema([
                                Flex::make([
                                    Select::make('herb_id')
                                        ->label('Rohstoff')
                                        ->searchable()
                                        ->required()
                                        ->options(fn (): array => Herb::query()->orderBy('name')->pluck('name', 'id')->all())
                                        ->disableOptionWhen(function ($value, $state, Get $get) {
                                            return collect($get('../*.herb_id'))
                                                ->reject(fn ($id) => $id == $state)
                                                ->filter()
                                                ->contains($value);
                                        }),
                                    TextInput::make('percentage')
                                        ->label('Anteil in %')
                                        ->numeric()
                                        ->inputMode('decimal')
                                        ->step(0.1)
                                        ->disabled(fn (Get $get) => $get('locked'))
                                        ->suffix('%')
                                        ->required(),
                                ]),
                            ])
                            ->afterStateHydrated(function (Get $get, Set $set) {
                                self::updateSum($get, $set);
                            })
                            ->afterStateUpdated(function (Get $get, Set $set) {
                                self::updateSum($get, $set);
                            })
                            ->debounce()
                            ->deleteAction(
                                fn (Action $action) => $action->after(fn (Get $get, Set $set) => self::updateSum($get, $set)),
                            ),
                    ]),
                ])->columnSpan('full'),
            ]);
    }

    /**
     * The recipe repeater is not bound to herb_product: recipes are written
     * only through PublishRecipeVersion. A filled recipe must sum to 100 %, and
     * a published recipe cannot be emptied.
     */
    protected static function recipeRule(?Product $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($record): void {
            $lines = collect($value ?? [])->filter(fn (array $line): bool => filled($line['herb_id'] ?? null));

            if ($lines->isEmpty()) {
                if ($record?->activeRecipeVersion()->exists()) {
                    $fail('Ein veröffentlichtes Rezept kann nicht geleert werden.');
                }

                return;
            }

            $sum = $lines->sum(fn (array $line): float => (float) ($line['percentage'] ?? 0));

            if (abs($sum - 100.0) > 0.01) {
                $fail('Das Rezept muss in Summe 100 % ergeben (aktuell '.number_format($sum, 1, ',', '.').' %).');
            }
        };
    }

    /**
     * Repeater state for a product's recipe: its active version, or the legacy
     * herb_product rows for products that were never published.
     *
     * @return list<array{herb_id: int, percentage: float}>
     */
    public static function recipeFormState(Product $product): array
    {
        $version = $product->activeRecipeVersion()->with('lines.item.herb')->first();

        if ($version !== null) {
            return $version->lines
                ->map(fn (RecipeLine $line): array => [
                    'herb_id' => $line->item->herb->id,
                    'percentage' => (float) $line->percentage,
                ])
                ->values()
                ->all();
        }

        return $product->recipeIngredients
            ->map(fn (RecipeIngredient $ingredient): array => [
                'herb_id' => $ingredient->herb_id,
                'percentage' => (float) $ingredient->percentage,
            ])
            ->values()
            ->all();
    }

    /**
     * Publish the submitted repeater rows as the product's recipe. An empty
     * recipe is left alone; the form rule stops a published one being emptied.
     *
     * @param  array<array-key, array{herb_id?: mixed, percentage?: mixed}>  $rows
     *
     * @throws ValidationException when the action rejects the recipe
     */
    public static function publishRecipe(Product $product, array $rows): void
    {
        $rows = collect($rows)->filter(fn (array $row): bool => filled($row['herb_id'] ?? null))->values();

        if ($rows->isEmpty()) {
            return;
        }

        $itemIds = Herb::query()->whereKey($rows->pluck('herb_id'))->pluck('item_id', 'id');
        $actor = auth()->user();

        try {
            app(PublishRecipeVersion::class)->execute(
                $product,
                $rows->map(fn (array $row): RecipeLineInput => new RecipeLineInput(
                    (int) $itemIds->get($row['herb_id']),
                    $row['percentage'],
                ))->all(),
                $actor instanceof User ? $actor : null,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['data.recipeIngredients' => $e->getMessage()]);
        }
    }

    public static function updateSum(Get $get, Set $set): void
    {
        $sum = collect($get('recipeIngredients'))
            ->filter(fn ($item) => ! empty($item['herb_id']) && ! empty($item['percentage']))
            ->map(fn ($item) => $item['percentage'])
            ->sum();

        $set('sum', round($sum, 1));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Name')
                    ->searchable(query: function (EloquentBuilder $query, string $search): EloquentBuilder {
                        return $query->where('name', 'like', "%{$search}%")
                            ->orWhereJsonContains('synonyms', $search)
                            ->orWhereRaw("LOWER(JSON_EXTRACT(synonyms, '\$')) LIKE ?", ['%'.mb_strtolower($search).'%']);
                    })
                    ->sortable(),
                VariantColumn::make('variants')
                    ->label('Varianten'),
                TextColumn::make('type.name')
                    ->label('Produktgruppe')
                    ->sortable(),
                IconColumn::make('exclude_from_statistics')
                    ->label('Statistik')
                    ->getStateUsing(fn (Product $record) => $record->exclude_from_statistics || $record->type->exclude_from_statistics)
                    ->boolean()
                    ->trueIcon('heroicon-o-x-circle')
                    ->falseIcon('heroicon-o-check-circle')
                    ->trueColor('danger')
                    ->falseColor('success')
                    ->tooltip(fn (Product $record) => ($record->exclude_from_statistics || $record->type->exclude_from_statistics) ? 'Wird in Statistiken ignoriert' : 'Wird ausgewertet'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('herbs')
                    ->label('Enthält Rohstoff')
                    ->relationship('herbs', 'name')
                    ->searchable()
                    ->preload()
                    ->multiple(),

                SelectFilter::make('type')
                    ->label('Produktgruppe')
                    ->relationship('type', 'name')
                    ->searchable()
                    ->preload(),

                TernaryFilter::make('statistics_status')
                    ->label('Statistik-Status')
                    ->placeholder('Alle Produkte')
                    ->trueLabel('Nur ausgeschlossene')
                    ->falseLabel('Nur aktive (in Statistik)')
                    ->queries(
                        true: fn (EloquentBuilder $query) => $query->where('exclude_from_statistics', true)
                            ->orWhereHas('type', fn ($q) => $q->where('exclude_from_statistics', true)),
                        false: fn (EloquentBuilder $query) => $query->where('exclude_from_statistics', false)
                            ->whereHas('type', fn ($q) => $q->where('exclude_from_statistics', false)),
                    ),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(4)
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}

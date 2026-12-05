<?php

namespace App\Filament\Resources\Containers;

use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Enums\NavigationGroup;
use App\Filament\Resources\Containers\Pages\EditContainer;
use App\Filament\Resources\Containers\Pages\ListContainers;
use App\Filament\Resources\StockDocuments\RelationManagers\LedgerEntriesRelationManager;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use UnitEnum;

/**
 * Gebinde: every received container with its live ledger stock. Containers
 * are never deleted or edited in quantity — they change only through the
 * ledger actions on the edit page and are closed ("Entsorgen") instead.
 */
class ContainerResource extends Resource
{
    protected static ?string $model = StockContainer::class;

    protected static ?string $slug = 'containers';

    protected static ?string $modelLabel = 'Gebinde';

    protected static ?string $pluralModelLabel = 'Gebinde';

    protected static ?string $recordTitleAttribute = 'charge';

    protected static ?int $navigationSort = 30;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Stock;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    public static function getGloballySearchableAttributes(): array
    {
        return ['charge', 'item.name'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            'Charge' => $record->charge,
            'Verbleibend' => Number::abbreviate((float) $record->remaining_quantity).'g',
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return trim("{$record->item?->name} {$record->specification}");
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['item', 'lot', 'delivery.supplier'])
            ->select('stock_containers.*')
            ->addSelect(['remaining_quantity' => StockQuery::remainingSubquery('stock_containers.id')]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('charge')
                    ->copyable()
                    ->badge()
                    ->size(TextSize::Large)
                    ->searchable(),
                TextColumn::make('item.name')
                    ->label('Inhalt')
                    ->description(fn (StockContainer $record): ?string => $record->specification ?: null)
                    ->limit(24)
                    ->sortable()
                    ->searchable(),
                IconColumn::make('bio')
                    ->sortable()
                    ->boolean(),
                TextColumn::make('initial_quantity')
                    ->label('Gebinde')
                    ->formatStateUsing(fn ($state): string => Number::kilos((float) $state, 1))
                    ->sortable(),
                TextColumn::make('remaining_quantity')
                    ->label('Gewicht aktuell')
                    ->state(fn (StockContainer $record): string => round((float) $record->remaining_quantity).'g'),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (ContainerStatus $state): string => $state->label())
                    ->color(fn (ContainerStatus $state): string => $state->color()),
                TextColumn::make('lot.status')
                    ->label('Freigabe')
                    ->badge()
                    ->state(fn (StockContainer $record): ?LotStatus => $record->lot?->status === LotStatus::Unrestricted ? null : $record->lot?->status)
                    ->formatStateUsing(fn (LotStatus $state): string => $state->label())
                    ->color(fn (LotStatus $state): string => $state->color())
                    ->icon(fn (LotStatus $state): string => $state === LotStatus::Blocked ? 'heroicon-m-lock-closed' : 'heroicon-m-clock')
                    ->placeholder('—'),
                TextColumn::make('delivery.supplier.shortname')
                    ->placeholder('Nicht zugeordnet')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Lieferant'),
                TextColumn::make('bestbefore')
                    ->toggleable()
                    ->label('MHD')
                    ->date('d.m.Y')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('item')
                    ->relationship('item', 'name', fn (Builder $query) => $query->rawMaterials())
                    ->label('Enthält Rohstoff')
                    ->searchable(),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(ContainerStatus::cases())->mapWithKeys(fn (ContainerStatus $status): array => [$status->value => $status->label()]))
                    ->default(ContainerStatus::Open->value),
                SelectFilter::make('lot_status')
                    ->label('Freigabe')
                    ->options(LotStatus::options())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['value'] ?? null),
                        fn (Builder $query) => $query->whereHas('lot', fn (Builder $lot) => $lot->where('status', $data['value'])),
                    )),
                TernaryFilter::make('bio')
                    ->label('Bio spezifiziert')
                    ->placeholder('Bio/Nicht-Bio')
                    ->trueLabel('Bio')
                    ->falseLabel('Nicht-Bio'),
                SelectFilter::make('expiry')
                    ->label('Haltbarkeit')
                    ->options([
                        'expired' => 'Abgelaufen',
                        'soon' => 'Läuft in 30 Tagen ab',
                        'valid' => 'Nicht abgelaufen',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'expired' => $query->whereDate('bestbefore', '<', today()),
                        'soon' => $query->whereDate('bestbefore', '>=', today())->whereDate('bestbefore', '<=', today()->addDays(30)),
                        'valid' => $query->whereDate('bestbefore', '>=', today()),
                        default => $query,
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(5)
            ->recordActions([
                EditAction::make()
                    ->button()
                    ->label('Bearbeiten'),
                static::discardAction(),
            ])
            ->toolbarActions([
                BulkAction::make('discard')
                    ->label('Alle Entsorgen')
                    ->color('danger')
                    ->icon('heroicon-o-trash')
                    ->modalHeading('Gebinde entsorgen?')
                    ->modalDescription('Der Restbestand wird als Verlust ausgebucht. Die Gebinde können danach nicht mehr verwendet werden.')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $records->each(fn (StockContainer $record) => static::discard($record));

                        Notification::make()->success()->title('Gebinde entsorgt')->send();
                    }),
            ]);
    }

    /**
     * "Entsorgen": book what is left as lost and close the container.
     */
    public static function discardAction(): Action
    {
        return Action::make('discard')
            ->button()
            ->label('Entsorgen')
            ->color('danger')
            ->icon('heroicon-o-trash')
            ->visible(fn (StockContainer $record): bool => $record->isOpen())
            ->modalHeading('Gebinde entsorgen?')
            ->modalDescription('Der Restbestand wird als Verlust ausgebucht. Das Gebinde kann danach nicht mehr verwendet werden.')
            ->requiresConfirmation()
            ->action(function (StockContainer $record): void {
                static::discard($record);

                Notification::make()->success()->title('Gebinde entsorgt')->send();
            });
    }

    public static function discard(StockContainer $container): void
    {
        $actor = auth()->user();

        app(CloseEmptyContainer::class)->execute(
            $container,
            StockMovementReason::Discard,
            actor: $actor instanceof User ? $actor : null,
            actorSource: ActorSource::Ui,
        );
    }

    /**
     * Item, lot number and received quantity are accounting facts fixed by
     * the receipt; only descriptive fields can be edited here.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.components.container-amount')
                    ->viewData(fn (?StockContainer $record): array => [
                        'breakdown' => $record === null ? null : app(StockQuery::class)->containerBreakdown([$record->id])->first(),
                    ])
                    ->columnSpan(2),
                Select::make('item_id')
                    ->label('Rohstoff')
                    ->relationship('item', 'name')
                    ->disabled(),
                Toggle::make('bio')
                    ->inline(false),
                TextInput::make('specification')
                    ->required()
                    ->label('Spezifikation')
                    ->maxLength(255),
                TextInput::make('charge')
                    ->disabled(),
                TextInput::make('initial_quantity')
                    ->label('Gebindegröße')
                    ->suffix('g')
                    ->disabled(),
                DatePicker::make('bestbefore')
                    ->label('MHD')
                    ->required(),
                DatePicker::make('steamed')
                    ->label('Letzte Dampfbehandlung'),
            ]);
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
            'index' => ListContainers::route('/'),
            'edit' => EditContainer::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}

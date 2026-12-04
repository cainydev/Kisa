<?php

namespace App\Filament\Resources\Bags;

use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Filament\Resources\Bags\Pages\EditBag;
use App\Filament\Resources\Bags\Pages\ListBags;
use App\Livewire\BagAmountBar;
use App\Models\Bag;
use App\Models\User;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

use function now;

class BagResource extends Resource
{
    protected static ?string $model = Bag::class;

    protected static ?string $modelLabel = 'Gebinde';

    protected static ?string $pluralModelLabel = 'Gebinde';

    protected static ?string $recordTitleAttribute = 'herb.name';

    protected static ?int $navigationSort = 20;

    protected static string|\UnitEnum|null $navigationGroup = 'Bestand';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        $free = Number::abbreviate($record->getCurrentWithTrashed());

        return [
            'Charge' => $record->charge,
            'Verbleibend' => "{$free}g",
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return "{$record->herb->name} {$record->specification}";
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return static::getEloquentQuery()->with(['herb']);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /**
     * @throws Exception
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('charge')
                    ->copyable()
                    ->badge()
                    ->size(TextSize::Large)
                    ->searchable(),
                TextColumn::make('herb.name')
                    ->label('Inhalt')
                    ->html()
                    ->formatStateUsing(function (Bag $record) {
                        $herb = str($record->herb->name)->limit(20);

                        return "<p class='font-semibold'>$herb</p><p class='text-gray-700 dark:text-gray-300'>$record->specification</p>";
                    })
                    ->sortable()
                    ->searchable(),
                IconColumn::make('bio')
                    ->sortable()
                    ->boolean(),
                TextColumn::make('size')
                    ->label('Gebinde')
                    ->numeric()
                    ->formatStateUsing(function (Bag $record) {
                        return $record->getSizeInKilo();
                    })
                    ->sortable(),
                TextColumn::make('current')
                    ->label('Gewicht aktuell')
                    ->state(fn (Bag $record): string => round($record->getCurrentWithTrashed()).'g'),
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
                SelectFilter::make('herb')
                    ->relationship('herb', 'name')
                    ->label('Enthält Rohstoff')
                    ->searchable(),
                TrashedFilter::make()
                    ->label('Entsorgte Gebinde')
                    ->placeholder('Ohne entsorgte Gebinde')
                    ->trueLabel('Mit entsorgten Gebinden')
                    ->falseLabel('Nur entsorgte Gebinde'),
                TernaryFilter::make('bio')
                    ->label('Bio spezifiziert')
                    ->placeholder('Bio/Nicht-Bio')
                    ->trueLabel('Bio')
                    ->falseLabel('Nicht-Bio'),
                TernaryFilter::make('bestbefore')
                    ->label('Haltbarkeit')
                    ->placeholder('Egal')
                    ->trueLabel('Abgelaufen')
                    ->falseLabel('Nicht abgelaufen')
                    ->query(function ($query, $state) {
                        if ($state === null || $state['value'] === null) {
                            return $query;
                        }

                        return $query->whereDate('bestbefore', $state['value'] ? '<' : '>=', now());
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(4)
            ->recordActions([
                EditAction::make()
                    ->button()
                    ->label('Bearbeiten'),
                DeleteAction::make()
                    ->button()
                    ->label('Entsorgen')
                    ->color('danger')
                    ->modalHeading('Gebinde entsorgen?')
                    ->modalDescription('Das Gebinde kann danach nicht mehr in der Abfüllung verwendet werden.')
                    ->requiresConfirmation()
                    ->using(fn (Bag $record): bool => static::discardBag($record))
                    ->successNotificationTitle('Gebinde entsorgt'),
                // Restoring a closed, ledger-backed sack would need a reversal.
                RestoreAction::make()
                    ->button()
                    ->hidden(fn (Bag $record): bool => ! $record->trashed() || static::isPosted($record))
                    ->label('Wiederherstellen')
                    ->successNotificationTitle('Gebinde wiederhergestellt'),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->label('Alle Entsorgen')
                    ->color('danger')
                    ->modalHeading('Gebinde entsorgen?')
                    ->modalDescription('Die Gebinde können danach nicht mehr in der Abfüllung verwendet werden.')
                    ->requiresConfirmation()
                    ->using(fn (Collection $records) => $records->each(fn (Bag $record): bool => static::discardBag($record)))
                    ->successNotificationTitle('Gebinde entsorgt'),
            ]);
    }

    /**
     * "Entsorgen" closes the sack through CloseEmptyContainer: the ledger
     * books whatever is left as lost and the legacy trashed/deleted_at columns
     * are written alongside. Already-discarded bags are left untouched.
     */
    public static function discardBag(Bag $bag): bool
    {
        $actor = auth()->user();

        app(CloseEmptyContainer::class)->execute(
            $bag,
            StockMovementReason::Discard,
            actor: $actor instanceof User ? $actor : null,
            actorSource: ActorSource::Ui,
        );

        return true;
    }

    /**
     * Whether the sack is already booked in the stock ledger. Its herb, charge,
     * size and waste are then accounting facts that only ledger documents may
     * change.
     */
    public static function isPosted(?Bag $bag): bool
    {
        return (bool) $bag?->ledgerEntries()->exists();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Livewire::make(BagAmountBar::class, fn ($record) => ['bag' => $record])
                    ->columnSpan(2)
                    ->hiddenOn(['create'])
                    ->hidden(fn (?Bag $record) => $record === null),
                Select::make('herb_id')
                    ->label('Rohstoff')
                    ->disabled(static fn (?Bag $record): bool => static::isPosted($record))
                    ->required()
                    ->relationship('herb', 'fullname')
                    ->searchable(),
                Toggle::make('bio')
                    ->default(true)
                    ->inline(false),
                TextInput::make('specification')
                    ->required()
                    ->label('Spezifikation')
                    ->maxLength(255),
                TextInput::make('charge')
                    ->disabled(static fn (?Bag $record): bool => static::isPosted($record))
                    ->required()
                    ->maxLength(255),
                TextInput::make('size')
                    ->disabled(static fn (?Bag $record): bool => static::isPosted($record))
                    ->required()
                    ->label('Gebindegröße')
                    ->suffix('g')
                    ->numeric(),
                Flex::make([
                    TextInput::make('trashed')
                        ->label('Ausschuss')
                        ->disabled(static fn (?Bag $record): bool => static::isPosted($record))
                        ->helperText(fn (?Bag $record): ?string => static::isPosted($record)
                            ? 'Verluste werden über „Verlust buchen“ erfasst.'
                            : null)
                        ->required()
                        ->live()
                        ->numeric()
                        ->grow()
                        ->maxWidth(null)
                        ->suffix('g')
                        ->default(0),
                    Actions::make([
                        Action::make('all')
                            ->label('Alles')
                            ->color('gray')
                            ->action(fn (Set $set, Bag $record) => $set('trashed', $record->getCurrent())),
                        Action::make('nothing')
                            ->label('Nichts')
                            ->color('gray')
                            ->action(fn (Set $set, Bag $record) => $set('trashed', 0)),
                    ])->grow(false)->hidden(static fn (?Bag $record): bool => static::isPosted($record)),
                ])->verticallyAlignEnd(),
                DatePicker::make('bestbefore')
                    ->label('MHD')
                    ->required(),
                DatePicker::make('steamed')
                    ->label('Letzte Dampfbehandlung'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBags::route('/'),
            'edit' => EditBag::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}

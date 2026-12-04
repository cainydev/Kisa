<?php

namespace App\Filament\Resources\Deliveries\RelationManagers;

use App\Domain\Stock\Actions\AddContainersToDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\ActorSource;
use App\Filament\Resources\Bags\BagResource;
use App\Models\Bag;
use App\Models\Herb;
use App\Models\User;
use DomainException;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class BagsRelationManager extends RelationManager
{
    protected static string $relationship = 'bags';

    protected static ?string $title = 'Positionen';

    protected static ?string $modelLabel = 'Position';

    protected static ?string $pluralModelLabel = 'Positionen';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('herb_id')
                    ->relationship('herb', 'fullname')
                    ->searchable()
                    ->label('Rohstoff')
                    ->disabled(fn (?Bag $record): bool => (bool) $record?->ledgerEntries()->exists())
                    ->required(),
                TextInput::make('specification')
                    ->label('Spezifikation')
                    ->hint('z.B. äqypt. BIO geschnitten')
                    ->required()
                    ->maxLength(255),
                TextInput::make('charge')
                    ->label('Chargennummer des Herstellers')
                    ->disabled(fn (?Bag $record): bool => (bool) $record?->ledgerEntries()->exists())
                    ->required()
                    ->maxLength(255),
                TextInput::make('size')
                    ->label('Gebindegröße')
                    ->disabled(fn (?Bag $record): bool => (bool) $record?->ledgerEntries()->exists())
                    ->numeric()
                    ->suffix('g')
                    ->required(),
                DatePicker::make('bestbefore')
                    ->required()
                    ->default(now()->addYears(2)),
                DatePicker::make('steamed'),
                Toggle::make('bio')
                    ->label('Bio-Zertifiziert')
                    ->inline(false)
                    ->default(true),
            ]);
    }

    /**
     * Receive one sack into the owning delivery and post its receipt.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Halt when the sack is rejected
     */
    protected function receiveBag(array $data): Bag
    {
        $actor = auth()->user();

        try {
            return app(AddContainersToDelivery::class)->execute(
                $this->getOwnerRecord(),
                [new ReceivedContainerInput(
                    itemId: (int) Herb::whereKey($data['herb_id'])->value('item_id'),
                    charge: (string) $data['charge'],
                    quantity: $data['size'],
                    bio: (bool) ($data['bio'] ?? true),
                    specification: (string) ($data['specification'] ?? ''),
                    bestBefore: filled($data['bestbefore'] ?? null) ? Carbon::parse($data['bestbefore']) : null,
                    steamed: filled($data['steamed'] ?? null) ? Carbon::parse($data['steamed']) : null,
                )],
                $actor instanceof User ? $actor : null,
                ActorSource::Ui,
            )->first();
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Gebinde nicht angelegt')->body($e->getMessage())->send();

            throw new Halt;
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function ($query) {
                $query->withTrashed();
            })
            ->columns([
                TextColumn::make('herb.fullname')
                    ->label('Rohstoff'),
                TextColumn::make('size')
                    ->label('Gebinde')
                    ->formatStateUsing(fn ($state) => "{$state}g"),
                TextColumn::make('charge')
                    ->label('Charge'),
                IconColumn::make('bio')
                    ->boolean(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make()
                    ->using(fn (array $data): Bag => $this->receiveBag($data)),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->label('Entsorgen')
                    ->using(fn (Bag $record): bool => BagResource::discardBag($record)),
                // Restoring a closed, ledger-backed sack would need a reversal.
                RestoreAction::make()
                    ->label('Aus dem Müll holen')
                    ->hidden(fn (Bag $record): bool => ! $record->trashed() || $record->ledgerEntries()->exists()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->using(fn (Collection $records) => $records->each(fn (Bag $record): bool => BagResource::discardBag($record))),
                ]),
            ]);
    }
}

<?php

namespace App\Filament\Resources\Deliveries\RelationManagers;

use App\Domain\Stock\Actions\AddContainersToDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Models\StockContainer;
use App\Filament\Resources\Containers\ContainerResource;
use App\Models\User;
use DomainException;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * The containers (Gebinde) of a delivery. New ones are received through the
 * ledger; existing ones only change their descriptive fields here.
 */
class ContainersRelationManager extends RelationManager
{
    protected static string $relationship = 'containers';

    protected static ?string $title = 'Positionen';

    protected static ?string $modelLabel = 'Position';

    protected static ?string $pluralModelLabel = 'Positionen';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('item_id')
                    ->relationship('item', 'name', fn (Builder $query) => $query->rawMaterials())
                    ->searchable()
                    ->preload()
                    ->label('Rohstoff')
                    ->disabledOn('edit')
                    ->required(),
                TextInput::make('specification')
                    ->label('Spezifikation')
                    ->hint('z.B. BIO geschnitten')
                    ->required()
                    ->maxLength(255),
                TextInput::make('charge')
                    ->label('Chargennummer des Herstellers')
                    ->disabledOn('edit')
                    ->required()
                    ->maxLength(255),
                TextInput::make('initial_quantity')
                    ->label('Gebindegröße')
                    ->disabledOn('edit')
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
     * Receive one container into the owning delivery and post its receipt.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Halt when the container is rejected
     */
    protected function receiveContainer(array $data): StockContainer
    {
        $actor = auth()->user();

        try {
            return app(AddContainersToDelivery::class)->execute(
                $this->getOwnerRecord(),
                [new ReceivedContainerInput(
                    itemId: (int) $data['item_id'],
                    charge: (string) $data['charge'],
                    quantity: $data['initial_quantity'],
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
            ->modifyQueryUsing(fn (Builder $query) => $query->with('item'))
            ->columns([
                TextColumn::make('item.name')
                    ->label('Rohstoff'),
                TextColumn::make('initial_quantity')
                    ->label('Gebinde')
                    ->formatStateUsing(fn ($state): string => Number::format((float) $state, maxPrecision: 3).'g'),
                TextColumn::make('charge')
                    ->label('Charge'),
                IconColumn::make('bio')
                    ->boolean(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (ContainerStatus $state): string => $state->label())
                    ->color(fn (ContainerStatus $state): string => $state->color()),
            ])
            ->headerActions([
                CreateAction::make()
                    ->using(fn (array $data): StockContainer => $this->receiveContainer($data)),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, StockContainer $record): array => [...$data, 'steamed' => $record->steamed?->toDateString()]),
                ContainerResource::discardAction(),
            ]);
    }
}

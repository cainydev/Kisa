<?php

namespace App\Filament\Resources\Bottles\RelationManagers;

use App\Domain\Production\Actions\CancelBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\UpdateBatchOutputs;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Filament\Resources\Bottles\BottleResource;
use App\Models\Variant;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The batches (Ansätze) of a production run with their outputs. A new line
 * opens a draft batch; drafts can be changed or removed, confirmed and
 * in-progress batches cancelled. Posted batches are history.
 */
class BatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'batches';

    protected static ?string $modelLabel = 'Ansatz';

    protected static ?string $pluralModelLabel = 'Ansätze';

    protected static ?string $title = 'Ansätze';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Flex::make([
                    Select::make('variant_id')
                        ->label('Produkt')
                        ->required()
                        ->options(fn (): array => Variant::query()->with('product')->get()
                            ->sortBy(fn (Variant $variant): string => "{$variant->product?->name} ".str_pad((string) $variant->size, 6, '0', STR_PAD_LEFT))
                            ->mapWithKeys(fn (Variant $variant): array => [$variant->id => "{$variant->product?->name} {$variant->size}g"])
                            ->all())
                        ->searchable()
                        ->grow(),
                    TextInput::make('count')
                        ->label('Anzahl')
                        ->required()
                        ->integer()
                        ->minValue(1)
                        ->default(1)
                        ->grow(false)
                        ->extraAttributes(['class' => 'w-24']),
                ])->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['product', 'outputs.variant']))
            ->recordTitle(fn (ProductionBatch $record): string => (string) $record->product?->name)
            ->paginated(false)
            ->columns([
                TextColumn::make('product.name')
                    ->label('Produkt'),
                TextColumn::make('outputs')
                    ->label('Positionen')
                    ->state(fn (ProductionBatch $record): string => $record->outputs
                        ->map(fn (BatchOutput $output): string => "{$output->quantity} × {$output->variant?->size}g")
                        ->implode(', '))
                    ->grow(),
                TextColumn::make('printed_lot_number')
                    ->label('Charge')
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (BatchStatus $state): string => $state->getLabel())
                    ->color(fn (BatchStatus $state): string => $state->getColor()),
                IconColumn::make('uploaded')
                    ->label('Hochgeladen')
                    ->boolean()
                    ->alignCenter()
                    ->state(fn (ProductionBatch $record): bool => $record->outputs->isNotEmpty()
                        && $record->outputs->every(fn (BatchOutput $output): bool => $output->uploaded_to_external)),
            ])
            ->headerActions([
                Action::make('recipes')
                    ->label('Zu den Rezepten')
                    ->icon('heroicon-s-book-open')
                    ->url(BottleResource::getUrl('recipes', ['record' => $this->getOwnerRecord()->getKey()]))
                    ->color('gray'),
                CreateAction::make()
                    ->label('Position hinzufügen')
                    ->using(fn (array $data): ProductionBatch => $this->openBatch($data)),
            ])
            ->recordActions([
                Action::make('editOutputs')
                    ->label('Bearbeiten')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (ProductionBatch $record): bool => $record->status === BatchStatus::Draft)
                    ->fillForm(fn (ProductionBatch $record): array => [
                        'outputs' => $record->outputs->map(fn (BatchOutput $output): array => [
                            'variant_id' => $output->variant_id,
                            'quantity' => $output->quantity,
                        ])->all(),
                    ])
                    ->schema(fn (ProductionBatch $record): array => [
                        Repeater::make('outputs')
                            ->label('Positionen')
                            ->schema([
                                Select::make('variant_id')
                                    ->label('Variante')
                                    ->options($record->product->variants()->orderBy('size')->get()
                                        ->mapWithKeys(fn (Variant $variant): array => [$variant->id => "{$variant->size}g"]))
                                    ->required(),
                                TextInput::make('quantity')
                                    ->label('Anzahl')
                                    ->integer()
                                    ->minValue(1)
                                    ->required(),
                            ])
                            ->columns(2)
                            ->minItems(1),
                    ])
                    ->action(fn (ProductionBatch $record, array $data) => $this->attempt(fn () => app(UpdateBatchOutputs::class)->execute(
                        $record,
                        collect($data['outputs'])
                            ->map(fn (array $row): BatchOutputInput => new BatchOutputInput((int) $row['variant_id'], (int) $row['quantity']))
                            ->values()
                            ->all(),
                    ))),
                Action::make('cancel')
                    ->label('Abbrechen')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (ProductionBatch $record): bool => in_array($record->status, [BatchStatus::Confirmed, BatchStatus::InProgress], true))
                    ->action(fn (ProductionBatch $record) => $this->attempt(fn () => app(CancelBatch::class)->execute($record))),
                DeleteAction::make()
                    ->using(fn (ProductionBatch $record): bool => $this->removeDraft($record))
                    ->modalDescription('Der Entwurf und seine Gebinde-Zuweisungen werden gelöscht.'),
            ]);
    }

    /**
     * A new line opens its own draft batch.
     *
     * @param  array<string, mixed>  $data
     */
    protected function openBatch(array $data): ProductionBatch
    {
        $variant = Variant::query()->with('product')->findOrFail($data['variant_id']);

        return $this->attempt(fn (): ProductionBatch => app(CreateProductionBatch::class)
            ->execute($this->getOwnerRecord(), $variant->product, [new BatchOutputInput($variant->id, (int) $data['count'])]));
    }

    protected function removeDraft(ProductionBatch $batch): bool
    {
        $batch->allocations()->get()->each->delete();
        $batch->outputs()->get()->each->delete();

        return (bool) $batch->delete();
    }

    /**
     * Run a batch action, turning a refusal into a notification.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws Halt when the action refused
     */
    protected function attempt(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Nicht möglich')->body($e->getMessage())->send();

            throw new Halt;
        }
    }
}

<?php

namespace App\Filament\Resources\Bottles\RelationManagers;

use App\Domain\Production\Actions\CancelBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\UpdateBatchOutputs;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Filament\Resources\Bottles\BottleResource;
use App\Models\BottlePosition;
use App\Models\Variant;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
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

class PositionsRelationManager extends RelationManager
{
    protected static string $relationship = 'positions';

    protected static string $model = BottlePosition::class;

    protected static ?string $modelLabel = 'Position';

    protected static ?string $pluralModelLabel = 'Positionen';

    protected static ?string $title = 'Positionen';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Flex::make([
                    Select::make('variant_id')
                        ->label('Produkt')
                        ->required()
                        ->live()
                        ->relationship('variant')
                        ->disabled(fn (?BottlePosition $record): bool => $record !== null && static::outputOf($record) !== null)
                        ->getOptionLabelFromRecordUsing(function (Variant $variant) {
                            return "{$variant->product->name} {$variant->size}g";
                        })
                        ->preload()
                        ->searchable()
                        ->grow(),
                    TextInput::make('count')
                        ->label('Anzahl')
                        ->required()
                        ->integer()
                        ->live()
                        ->default(1)
                        ->grow(false)
                        ->extraAttributes(['class' => 'w-24']),
                ])->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitle(function (BottlePosition $record) {
                return "{$record->variant->product->name} {$record->variant->size}g";
            })
            ->paginated(false)
            ->columns([
                TextColumn::make('count')
                    ->alignEnd()
                    ->label(''),
                TextColumn::make('times')->state('×')->label(''),
                TextColumn::make('variant.product.name')
                    ->label('Produkt'),
                TextColumn::make('variant.size')
                    ->label('Variante')
                    ->alignCenter()
                    ->formatStateUsing(fn ($state) => "{$state}g")
                    ->badge(),
                TextColumn::make('charge')
                    ->grow(),
                IconColumn::make('is_bottled')
                    ->label('Abgefüllt')
                    ->boolean()
                    ->alignCenter()
                    ->getStateUsing(function (BottlePosition $record) {
                        return $record->hasAllBags();
                    }),
                IconColumn::make('uploaded')
                    ->label('Hochgeladen')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->headerActions([
                Action::make('recipes')
                    ->label('Zu den Rezepten')
                    ->icon('heroicon-s-book-open')
                    ->url(BottleResource::getUrl('recipes', [
                        'record' => $this->getOwnerRecord()->getKey(),
                    ]))
                    ->color('gray'),
                CreateAction::make()
                    ->using(fn (array $data): BottlePosition => $this->openBatch($data)),
            ])
            ->recordActions([
                EditAction::make()
                    ->hidden(fn (BottlePosition $record): bool => ! $this->isEditablePosition($record))
                    ->using(fn (BottlePosition $record, array $data): BottlePosition => $this->changeCount($record, (int) $data['count'])),
                DeleteAction::make()
                    ->hidden(fn (BottlePosition $record): bool => ! $this->isDeletablePosition($record))
                    ->using(fn (BottlePosition $record): bool => $this->removePosition($record))
                    ->modalDescription('Möchten Sie diese Position wirklich löschen? Falls bereits Rohstoffe zugewiesen wurden, werden diese vorher als nicht mehr zugewiesen markiert.'),
            ]);
    }

    /**
     * The batch output a position stands for, if it belongs to a batch.
     */
    public static function outputOf(BottlePosition $position): ?BatchOutput
    {
        return BatchOutput::query()->with('batch')->where('legacy_bottle_position_id', $position->id)->first();
    }

    /**
     * A new position opens its own draft batch.
     *
     * @param  array<string, mixed>  $data
     */
    protected function openBatch(array $data): BottlePosition
    {
        $variant = Variant::findOrFail($data['variant_id']);

        return $this->attempt(fn (): BottlePosition => app(CreateProductionBatch::class)
            ->execute($this->getOwnerRecord(), $variant->product, [new BatchOutputInput($variant->id, (int) $data['count'])])
            ->outputs
            ->first()
            ->legacyPosition);
    }

    protected function isEditablePosition(BottlePosition $position): bool
    {
        $output = static::outputOf($position);

        return $output === null || $output->batch->status === BatchStatus::Draft;
    }

    protected function isDeletablePosition(BottlePosition $position): bool
    {
        $output = static::outputOf($position);

        if ($output === null) {
            return true;
        }

        return $output->batch->status === BatchStatus::Draft
            || ($output->batch->status->isMutable() && $output->batch->outputs()->count() === 1);
    }

    protected function changeCount(BottlePosition $position, int $count): BottlePosition
    {
        $output = static::outputOf($position);

        if ($output === null) {
            $position->update(['count' => $count]);

            return $position;
        }

        $this->attempt(fn () => app(UpdateBatchOutputs::class)->execute(
            $output->batch,
            $output->batch->outputs
                ->map(fn (BatchOutput $other): BatchOutputInput => new BatchOutputInput(
                    $other->variant_id,
                    $other->is($output) ? $count : $other->quantity,
                ))
                ->all(),
        ));

        return $position->refresh();
    }

    protected function removePosition(BottlePosition $position): bool
    {
        $output = static::outputOf($position);

        if ($output === null) {
            return (bool) $position->delete();
        }

        $others = $output->batch->outputs->reject(fn (BatchOutput $other): bool => $other->is($output));

        $this->attempt(fn () => $others->isEmpty()
            ? app(CancelBatch::class)->execute($output->batch)
            : app(UpdateBatchOutputs::class)->execute(
                $output->batch,
                $others->map(fn (BatchOutput $other): BatchOutputInput => new BatchOutputInput($other->variant_id, $other->quantity))->values()->all(),
            ));

        return true;
    }

    /**
     * Run a batch action, turning a refusal into a notification.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     *
     * @throws Halt when the action refused
     */
    protected function attempt(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Nicht möglich')->body($e->getMessage())->send();

            throw new Halt;
        }
    }
}

<?php

namespace App\Filament\Resources\Bottles\RelationManagers;

use App\Domain\Production\Actions\CancelBatch;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Filament\Resources\Bottles\BottleResource;
use App\Models\Bottle;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Non-draft batches of a production run (confirmed, in progress, posted,
 * reversed, or cancelled). Draft positions are edited inline in the repeater
 * above so a position is never shown twice on the same screen.
 */
class BatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'batches';

    protected static ?string $modelLabel = 'Position';

    protected static ?string $pluralModelLabel = 'Positionen';

    protected static ?string $title = 'Gebuchte & laufende Positionen';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Bottle
            && $ownerRecord->batches()->where('status', '!=', BatchStatus::Draft->value)->exists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->where('status', '!=', BatchStatus::Draft->value)
                ->with(['product', 'outputs.variant']))
            ->recordTitle(fn (ProductionBatch $record): string => (string) $record->product?->name)
            ->paginated(false)
            ->columns([
                TextColumn::make('product.name')
                    ->label('Produkt')
                    ->weight('semibold'),
                TextColumn::make('outputs')
                    ->label('Menge')
                    ->state(fn (ProductionBatch $record): string => $record->outputs
                        ->map(fn (BatchOutput $output): string => "{$output->quantity} × {$output->variant?->size} g")
                        ->implode(', '))
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->grow(),
                TextColumn::make('printed_lot_number')
                    ->label('Charge')
                    ->badge()
                    ->color('success')
                    ->icon('heroicon-s-hashtag')
                    ->copyable()
                    ->copyMessage('Charge kopiert')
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
            ->recordActions([
                Action::make('recipes')
                    ->label('Rezepte')
                    ->icon('heroicon-o-book-open')
                    ->color('gray')
                    ->button()
                    ->visible(fn (ProductionBatch $record): bool => $record->status !== BatchStatus::Cancelled)
                    ->url(fn (ProductionBatch $record): string => BottleResource::getUrl('recipes', [
                        'record' => $this->getOwnerRecord(),
                        'batch' => $record->id,
                    ])),
                Action::make('cancel')
                    ->label('Abbrechen')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (ProductionBatch $record): bool => in_array($record->status, [BatchStatus::Confirmed, BatchStatus::InProgress], true))
                    ->action(fn (ProductionBatch $record) => $this->attempt(fn () => app(CancelBatch::class)->execute($record))),
            ]);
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

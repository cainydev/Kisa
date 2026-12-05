<?php

namespace App\Filament\Resources\Items\Pages;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Actions\PostPooledInventoryAdjustment;
use App\Domain\Stock\Actions\ReceivePooledStock;
use App\Domain\Stock\Actions\RecordPooledStockLoss;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Support\PooledStock;
use App\Domain\Stock\Support\Thousandths;
use App\Filament\Resources\Items\ItemResource;
use App\Models\User;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;

/**
 * @property Item $record
 */
class EditItem extends EditRecord
{
    protected static string $resource = ItemResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        if (! $this->record->isPackaging()) {
            return null;
        }

        return 'Verpackung · Bestand '.$this->record->formatQuantity($this->onHand());
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->receiveAction(),
            $this->recordLossAction(),
            $this->adjustAction(),
            DeleteAction::make(),
        ];
    }

    protected function receiveAction(): Action
    {
        return Action::make('receivePooled')
            ->label('Zugang buchen')
            ->icon('heroicon-o-plus-circle')
            ->visible(fn (): bool => $this->record->isPooled())
            ->schema([
                TextInput::make('quantity')
                    ->label('Menge')
                    ->numeric()
                    ->minValue(1)
                    ->suffix('Stk.')
                    ->extraInputAttributes(['class' => 'tabular-nums', 'inputmode' => 'numeric'])
                    ->required(),
                DateTimePicker::make('occurred_at')
                    ->label('Zeitpunkt')
                    ->default(now())
                    ->required(),
                Textarea::make('note')
                    ->label('Notiz'),
            ])
            ->action(fn (array $data) => $this->attempt(
                fn () => app(ReceivePooledStock::class)->execute(
                    $this->record,
                    $data['quantity'],
                    occurredAt: Carbon::parse($data['occurred_at']),
                    actor: $this->actor(),
                    actorSource: ActorSource::Ui,
                    note: $data['note'] ?? null,
                ),
                'Zugang gebucht',
            ));
    }

    protected function recordLossAction(): Action
    {
        return Action::make('recordPooledLoss')
            ->label('Verlust buchen')
            ->icon('heroicon-o-minus-circle')
            ->color('gray')
            ->visible(fn (): bool => $this->record->isPooled())
            ->schema([
                TextInput::make('quantity')
                    ->label('Menge')
                    ->numeric()
                    ->minValue(1)
                    ->suffix('Stk.')
                    ->extraInputAttributes(['class' => 'tabular-nums', 'inputmode' => 'numeric'])
                    ->required(),
                Select::make('reason')
                    ->label('Grund')
                    ->options(StockMovementReason::options(RecordStockLoss::REASONS))
                    ->default(StockMovementReason::Discard->value)
                    ->required(),
                Textarea::make('note')
                    ->label('Notiz'),
            ])
            ->action(fn (array $data) => $this->attempt(
                fn () => app(RecordPooledStockLoss::class)->execute(
                    $this->record,
                    $data['quantity'],
                    StockMovementReason::from($data['reason']),
                    actor: $this->actor(),
                    actorSource: ActorSource::Ui,
                    note: $data['note'] ?? null,
                ),
                'Verlust gebucht',
            ));
    }

    protected function adjustAction(): Action
    {
        return Action::make('adjustPooled')
            ->label('Bestandskorrektur')
            ->icon('heroicon-o-scale')
            ->color('gray')
            ->visible(fn (): bool => $this->record->isPooled())
            ->fillForm(fn (): array => ['counted' => $this->onHand()])
            ->schema([
                TextInput::make('counted')
                    ->label('Gezählter Bestand')
                    ->helperText(fn (): string => 'Laut Bestand: '.$this->record->formatQuantity($this->onHand()).'. Die Differenz wird gebucht.')
                    ->numeric()
                    ->minValue(0)
                    ->suffix('Stk.')
                    ->extraInputAttributes(['class' => 'tabular-nums', 'inputmode' => 'numeric'])
                    ->required(),
                Textarea::make('note')
                    ->label('Notiz'),
            ])
            ->action(fn (array $data) => $this->attempt(
                fn () => app(PostPooledInventoryAdjustment::class)->execute(
                    $this->record,
                    $data['counted'],
                    StockMovementReason::InventoryCount,
                    actor: $this->actor(),
                    actorSource: ActorSource::Ui,
                    note: $data['note'] ?? null,
                ),
                'Bestand korrigiert',
            ));
    }

    /**
     * Run a stock action, turning a refusal into a danger notification.
     */
    protected function attempt(Closure $callback, string $success): void
    {
        try {
            $callback();
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Buchung nicht möglich')->body($e->getMessage())->send();

            return;
        }

        $this->record->refresh();
        $this->dispatch('$refresh');

        Notification::make()->success()->title($success)->send();
    }

    protected function onHand(): float
    {
        return PooledStock::onHand($this->record) / Thousandths::SCALE;
    }

    protected function actor(): ?User
    {
        $actor = auth()->user();

        return $actor instanceof User ? $actor : null;
    }
}

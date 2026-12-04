<?php

namespace App\Filament\Resources\Bags\Pages;

use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Actions\PostInventoryAdjustment;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\Actions\ReleaseLot;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Support\Thousandths;
use App\Filament\Resources\Bags\BagResource;
use App\Models\Bag;
use App\Models\User;
use App\Traits\HasBackUrl;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Carbon;

/**
 * @property Bag $record
 */
class EditBag extends EditRecord
{
    use HasBackUrl;

    protected static string $resource = BagResource::class;

    private const ADJUSTMENT_REASONS = [
        StockMovementReason::InventoryCount,
        StockMovementReason::FillVariance,
        StockMovementReason::Moisture,
        StockMovementReason::Spillage,
        StockMovementReason::Sample,
        StockMovementReason::Expired,
    ];

    protected function afterSave(): void
    {
        $this->dispatch("bag.{$this->record->id}.updated");
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->color('gray')
                ->label('Zurück')
                ->url($this->backUrl),
            $this->closeEmptyAction(),
            $this->recordLossAction(),
            $this->adjustStockAction(),
            $this->blockLotAction(),
            $this->releaseLotAction(),
            DeleteAction::make()
                ->button()
                ->label('Entsorgen')
                ->color('danger')
                ->modalHeading('Gebinde entsorgen?')
                ->modalDescription('Das Gebinde kann danach nicht mehr in der Abfüllung verwendet werden.')
                ->requiresConfirmation()
                ->using(fn (Bag $record): bool => BagResource::discardBag($record))
                ->successNotificationTitle('Gebinde entsorgt'),
            RestoreAction::make()
                ->button()
                ->hidden(fn (Bag $record): bool => ! $record->trashed() || BagResource::isPosted($record))
                ->label('Wiederherstellen')
                ->successNotificationTitle('Gebinde wiederhergestellt'),
        ];
    }

    protected function closeEmptyAction(): Action
    {
        return Action::make('closeEmpty')
            ->label('Gebinde ist leer')
            ->icon('heroicon-o-archive-box-x-mark')
            ->color('gray')
            ->visible(fn (): bool => ! $this->record->trashed())
            ->requiresConfirmation()
            ->modalHeading('Gebinde als leer schließen?')
            ->modalDescription(fn (): string => 'Laut Bestand sind noch '.$this->onHandGrams().' g im Gebinde. '
                .'Sie werden als Abfüllschwund ausgebucht und das Gebinde wird geschlossen.')
            ->action(fn () => $this->attempt(
                fn () => app(CloseEmptyContainer::class)->execute(
                    $this->record,
                    StockMovementReason::FillVariance,
                    actor: $this->actor(),
                    actorSource: ActorSource::Ui,
                ),
                'Gebinde geschlossen',
            ));
    }

    protected function recordLossAction(): Action
    {
        return Action::make('recordLoss')
            ->label('Verlust buchen')
            ->icon('heroicon-o-minus-circle')
            ->color('gray')
            ->visible(fn (): bool => ! $this->record->trashed())
            ->schema([
                TextInput::make('quantity')
                    ->label('Menge')
                    ->numeric()
                    ->minValue(0.001)
                    ->suffix('g')
                    ->required(),
                Select::make('reason')
                    ->label('Grund')
                    ->options(StockMovementReason::options(RecordStockLoss::REASONS))
                    ->default(StockMovementReason::Spillage->value)
                    ->required(),
                DateTimePicker::make('occurred_at')
                    ->label('Zeitpunkt')
                    ->default(now())
                    ->required(),
                Textarea::make('note')
                    ->label('Notiz'),
            ])
            ->action(fn (array $data) => $this->attempt(
                fn () => app(RecordStockLoss::class)->execute(
                    $this->record,
                    $data['quantity'],
                    StockMovementReason::from($data['reason']),
                    occurredAt: Carbon::parse($data['occurred_at']),
                    actor: $this->actor(),
                    actorSource: ActorSource::Ui,
                    note: $data['note'] ?? null,
                ),
                'Verlust gebucht',
            ));
    }

    protected function adjustStockAction(): Action
    {
        return Action::make('adjustStock')
            ->label('Bestandskorrektur')
            ->icon('heroicon-o-scale')
            ->color('gray')
            ->visible(fn (): bool => ! $this->record->trashed())
            ->schema([
                TextInput::make('delta')
                    ->label('Abweichung')
                    ->helperText('Positiv bei Mehrbestand, negativ bei Fehlbestand.')
                    ->numeric()
                    ->suffix('g')
                    ->required(),
                Select::make('reason')
                    ->label('Grund')
                    ->options(StockMovementReason::options(self::ADJUSTMENT_REASONS))
                    ->default(StockMovementReason::InventoryCount->value)
                    ->required(),
                DateTimePicker::make('occurred_at')
                    ->label('Zeitpunkt')
                    ->default(now())
                    ->required(),
                Textarea::make('note')
                    ->label('Notiz'),
            ])
            ->action(fn (array $data) => $this->attempt(
                fn () => app(PostInventoryAdjustment::class)->execute(
                    $this->record,
                    $data['delta'],
                    StockMovementReason::from($data['reason']),
                    occurredAt: Carbon::parse($data['occurred_at']),
                    actor: $this->actor(),
                    actorSource: ActorSource::Ui,
                    note: $data['note'] ?? null,
                ),
                'Bestand korrigiert',
            ));
    }

    protected function blockLotAction(): Action
    {
        return Action::make('blockLot')
            ->label('Charge sperren')
            ->icon('heroicon-o-lock-closed')
            ->color('danger')
            ->visible(fn (): bool => $this->record->lot->status !== LotStatus::Blocked)
            ->modalDescription('Alle Gebinde dieser Charge werden gesperrt und in die Quarantäne umgebucht.')
            ->schema([
                Textarea::make('reason')
                    ->label('Grund der Sperrung')
                    ->required(),
            ])
            ->action(fn (array $data) => $this->attempt(
                fn () => app(BlockLot::class)->execute($this->record->lot, $data['reason'], $this->actor(), ActorSource::Ui),
                'Charge gesperrt',
            ));
    }

    protected function releaseLotAction(): Action
    {
        return Action::make('releaseLot')
            ->label('Charge freigeben')
            ->icon('heroicon-o-lock-open')
            ->color('success')
            ->visible(fn (): bool => in_array($this->record->lot->status, [LotStatus::QualityInspection, LotStatus::Blocked], true))
            ->modalDescription('Die Charge wird freigegeben und ihr Bestand aus der Quarantäne ins Lager umgebucht.')
            ->schema([
                Textarea::make('note')
                    ->label('Notiz'),
            ])
            ->action(fn (array $data) => $this->attempt(
                fn () => app(ReleaseLot::class)->execute($this->record->lot, $data['note'] ?? null, $this->actor(), ActorSource::Ui),
                'Charge freigegeben',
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
        $this->refreshFormData(['trashed']);
        $this->dispatch("bag.{$this->record->id}.updated");

        Notification::make()->success()->title($success)->send();
    }

    /**
     * Quantity the ledger still holds for this container across warehouse and quarantine.
     */
    protected function onHandGrams(): string
    {
        $total = $this->record->stockBalances()
            ->whereHas('location', fn ($query) => $query->where('type', 'internal'))
            ->get()
            ->sum(fn (StockBalance $balance): int => Thousandths::parse($balance->getRawOriginal('quantity_on_hand')));

        return Thousandths::format($total);
    }

    protected function actor(): ?User
    {
        $actor = auth()->user();

        return $actor instanceof User ? $actor : null;
    }
}

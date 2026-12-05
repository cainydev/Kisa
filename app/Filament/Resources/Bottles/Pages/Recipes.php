<?php

namespace App\Filament\Resources\Bottles\Pages;

use App\Domain\Production\Actions\CancelBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\MergeBatches;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\Actions\ReverseProductionBatch;
use App\Domain\Production\Actions\SplitBatch;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Enums\ActorSource;
use App\Filament\Resources\Bottles\BottleResource;
use App\Filament\Support\StockUploadNotification;
use App\Models\Bottle;
use App\Models\User;
use App\Services\Billbee\StockUploadStatus;
use App\Services\Billbee\UploadBottlePositionStock;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\IconSize;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * The shop-floor production screen of one run: one tab per mix, the units it
 * fills, and the containers each material is drawn from. One button finishes
 * a mix; the bookkeeping steps behind it (confirming, posting, numbering)
 * happen on their own.
 */
class Recipes extends Page implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    protected static string $resource = BottleResource::class;

    public Bottle $bottle;

    #[Url(as: 'batch', keep: true)]
    public ?int $activeBatchId = null;

    protected string $view = 'filament.resources.bottle-resource.pages.recipes';

    public function mount(int $record): void
    {
        $this->bottle = Bottle::findOrFail($record);
        $this->ensureActiveBatch();
    }

    public function getTitle(): string|Htmlable
    {
        return "Rezepte {$this->bottle->date->format('d.m.Y')}";
    }

    /**
     * The run's mixes, cancelled ones left out.
     *
     * @return Collection<int, ProductionBatch>
     */
    #[Computed]
    public function batches(): Collection
    {
        return $this->bottle->batches()
            ->where('status', '!=', BatchStatus::Cancelled->value)
            ->with(['product', 'outputs.variant', 'allocations', 'recipeVersion.lines'])
            ->orderBy('id')
            ->get();
    }

    #[Computed]
    public function activeBatch(): ?ProductionBatch
    {
        return $this->batches->firstWhere('id', $this->activeBatchId);
    }

    public function selectBatch(int $batchId): void
    {
        $this->activeBatchId = $batchId;
        $this->refreshBatches();
    }

    /**
     * Badge of a mix's tab: its unit count, or the fill size when it fills one variant.
     */
    public function tabBadge(ProductionBatch $batch): string
    {
        return $batch->outputs->count() === 1
            ? "{$batch->outputs->first()->variant?->size} g"
            : (string) $batch->outputs->count();
    }

    public function tabIcon(ProductionBatch $batch): ?string
    {
        if ($batch->status === BatchStatus::Posted) {
            return 'heroicon-m-check-circle';
        }

        if ($this->isFullyAllocated($batch)) {
            return 'heroicon-m-check';
        }

        return null;
    }

    public function tabBadgeColor(ProductionBatch $batch): string
    {
        if ($batch->status === BatchStatus::Posted) {
            return 'success';
        }

        if ($this->isFullyAllocated($batch)) {
            return 'info';
        }

        return 'gray';
    }

    /**
     * Every recipe material has a container drawn for it.
     */
    public function isFullyAllocated(ProductionBatch $batch): bool
    {
        $allocated = $batch->allocatedMaterials();

        return $batch->recipeVersion !== null
            && $batch->recipeVersion->lines->every(fn ($line): bool => ($allocated[$line->item_id] ?? 0) > 0);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => BatchOutput::query()
                ->where('production_batch_id', $this->activeBatchId ?? 0)
                ->with(['variant.product', 'batch']))
            ->columnManager(false)
            ->paginated(false)
            ->columns([
                TextColumn::make('quantity')
                    ->alignEnd()
                    ->weight('semibold')
                    ->label(''),
                TextColumn::make('times')->state('×')->label(''),
                TextColumn::make('variant.product.name')
                    ->label('Produkt'),
                TextColumn::make('variant.size')
                    ->label('')
                    ->formatStateUsing(fn ($state): string => "{$state} g")
                    ->grow()
                    ->badge(),
                TextColumn::make('variant.stock')
                    ->label('Bestand')
                    ->numeric(),
                TextColumn::make('batch.printed_lot_number')
                    ->label('Charge')
                    ->badge()
                    ->color('success')
                    ->icon('heroicon-s-hashtag')
                    ->copyable()
                    ->copyMessage('Charge kopiert')
                    ->placeholder('—')
                    ->grow(),
            ])
            ->recordActions([
                Action::make('upload')
                    ->visible(fn (BatchOutput $record): bool => $record->batch->status === BatchStatus::Posted)
                    ->disabled(fn (BatchOutput $record): bool => $record->uploaded_to_external)
                    ->label(fn (BatchOutput $record): string => $record->uploaded_to_external ? 'Eingelagert' : 'Einlagern')
                    ->action(fn (BatchOutput $record) => $this->upload($record))
                    ->button()
                    ->color('gray')
                    ->icon('icon-billbee')
                    ->iconSize(IconSize::Large),
                ActionGroup::make([
                    Action::make('mixSeparately')
                        ->label('Einzeln mischen')
                        ->icon('heroicon-o-scissors')
                        ->requiresConfirmation()
                        ->modalDescription('Diese Position wird als eigener Ansatz gemischt und bekommt eine eigene Charge.')
                        ->action(fn (BatchOutput $record) => $this->attempt(
                            function () use ($record): void {
                                $split = app(SplitBatch::class)->execute($record->batch, [$record->id]);
                                $this->activeBatchId = $split->id;
                            },
                            'Position wird einzeln gemischt',
                        )),
                ])
                    ->visible(fn (BatchOutput $record): bool => $record->batch->status === BatchStatus::Draft
                        && $record->batch->outputs()->count() > 1),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Zurück')
                ->color('gray')
                ->url(BottleResource::getUrl('edit', ['record' => $this->bottle->id])),
            $this->completeAction(),
            ActionGroup::make([
                $this->mergeAction(),
                $this->cancelAction(),
                $this->reverseAction(),
            ])->color('gray'),
        ];
    }

    /**
     * Finish the active mix: confirm it if still a draft, then post it. Asks
     * only when the weighed grams differ from the recipe.
     */
    public function completeAction(): Action
    {
        return Action::make('complete')
            ->label('Abschließen')
            ->icon('heroicon-o-check-badge')
            ->visible(fn (): bool => (bool) $this->activeBatch?->status->isMutable())
            ->disabled(fn (): bool => ! $this->isFullyAllocated($this->activeBatch))
            ->tooltip(fn (): ?string => $this->isFullyAllocated($this->activeBatch) ? null : 'Erst allen Rohstoffen ein Gebinde zuweisen.')
            ->modal(fn (): bool => $this->hasVariance($this->activeBatch))
            ->requiresConfirmation(fn (): bool => $this->hasVariance($this->activeBatch))
            ->modalHeading('Abweichung zum Rezept')
            ->modalDescription('Die gewogenen Mengen weichen um mehr als 0,5 g vom Rezept ab.')
            ->modalSubmitActionLabel('Trotzdem abschließen')
            ->schema(fn (): array => $this->hasVariance($this->activeBatch) ? [
                Toggle::make('allow_variance')
                    ->label('Gewogene Mengen trotzdem buchen')
                    ->accepted(),
            ] : [])
            ->action(fn (array $data) => $this->attempt(function () use ($data): void {
                $batch = $this->activeBatch;

                if ($batch->status === BatchStatus::Draft) {
                    $batch = app(ConfirmBatch::class)->execute($batch);
                }

                app(PostProductionBatch::class)->execute(
                    $batch,
                    $this->actor(),
                    ActorSource::Ui,
                    allowVariance: (bool) ($data['allow_variance'] ?? false),
                );
            }, 'Abgeschlossen'));
    }

    public function mergeAction(): Action
    {
        return Action::make('merge')
            ->label('Mit anderem Ansatz mischen')
            ->icon('heroicon-o-link')
            ->visible(fn (): bool => $this->mergeCandidates()->isNotEmpty())
            ->schema(fn (): array => [
                Select::make('source')
                    ->label('Ansatz')
                    ->options($this->mergeCandidates()->mapWithKeys(fn (ProductionBatch $other): array => [
                        $other->id => $other->outputs->map(fn (BatchOutput $output): string => "{$output->quantity} × {$output->variant?->size} g")->implode(', '),
                    ]))
                    ->required(),
            ])
            ->action(fn (array $data) => $this->attempt(
                fn () => app(MergeBatches::class)->execute($this->activeBatch, ProductionBatch::findOrFail($data['source'])),
                'Ansätze zusammengeführt',
            ));
    }

    public function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Abbrechen')
            ->icon('heroicon-o-x-mark')
            ->color('danger')
            ->visible(fn (): bool => (bool) $this->activeBatch?->status->isMutable())
            ->requiresConfirmation()
            ->modalDescription('Der Ansatz wird verworfen. Gebucht wurde noch nichts.')
            ->action(fn () => $this->attempt(fn () => app(CancelBatch::class)->execute($this->activeBatch), 'Ansatz abgebrochen'));
    }

    public function reverseAction(): Action
    {
        return Action::make('reverse')
            ->label('Stornieren')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->visible(fn (): bool => ($batch = $this->activeBatch)?->status === BatchStatus::Posted
                && $batch->consumption_document_id !== null
                && ! $batch->outputs->contains('uploaded_to_external', true))
            ->requiresConfirmation()
            ->modalDescription('Der gebuchte Verbrauch wird storniert und die Mengen gehen zurück in die Gebinde.')
            ->action(fn () => $this->attempt(
                fn () => app(ReverseProductionBatch::class)->execute($this->activeBatch, $this->actor(), ActorSource::Ui),
                'Ansatz storniert',
            ));
    }

    #[On('batch-allocations-updated')]
    public function refreshBatches(): void
    {
        unset($this->batches, $this->activeBatch);
    }

    protected function upload(BatchOutput $output): void
    {
        $output->loadMissing('legacyPosition');

        if ($output->legacyPosition === null) {
            Notification::make()->danger()->title('Keine Position zum Einlagern vorhanden')->send();

            return;
        }

        $result = app(UploadBottlePositionStock::class)->handle($output->legacyPosition);

        if (in_array($result->status, [StockUploadStatus::Uploaded, StockUploadStatus::AlreadyUploaded], true)) {
            $output->update(['uploaded_to_external' => true]);
        }

        StockUploadNotification::make($result)->send();
        $this->refreshBatches();
    }

    /**
     * Other drafts of the active mix's product in this run.
     *
     * @return Collection<int, ProductionBatch>
     */
    protected function mergeCandidates(): Collection
    {
        $batch = $this->activeBatch;

        if ($batch?->status !== BatchStatus::Draft) {
            return collect();
        }

        return $this->batches->filter(fn (ProductionBatch $other): bool => $other->id !== $batch->id
            && $other->status === BatchStatus::Draft
            && $other->product_id === $batch->product_id);
    }

    protected function hasVariance(?ProductionBatch $batch): bool
    {
        if ($batch === null) {
            return false;
        }

        $allocated = $batch->allocatedMaterials();

        return collect($batch->requiredMaterials())->contains(
            fn (int $required, int $itemId): bool => abs(($allocated[$itemId] ?? 0) - $required) > PostProductionBatch::TOLERANCE
        );
    }

    protected function ensureActiveBatch(): void
    {
        if ($this->activeBatchId === null || $this->activeBatch === null) {
            $this->activeBatchId = $this->batches->first()?->id;
        }

        $this->refreshBatches();
    }

    /**
     * Run a production step, turning a refusal into a danger notification.
     */
    protected function attempt(Closure $callback, string $success): void
    {
        try {
            $callback();
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Nicht möglich')->body($e->getMessage())->send();

            return;
        } finally {
            $this->refreshBatches();
            $this->ensureActiveBatch();
        }

        Notification::make()->success()->title($success)->send();
    }

    protected function actor(): ?User
    {
        $actor = auth()->user();

        return $actor instanceof User ? $actor : null;
    }
}

<?php

namespace App\Filament\Widgets;

use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Domain\Reporting\Models\ItemForecast;
use App\Domain\Stock\DTOs\ItemStock;
use App\Domain\Stock\Services\StockQuery;
use App\Filament\Tables\Columns\SparklineColumn;
use App\Jobs\RegenerateItemForecasts;
use App\Livewire\ForecastProgress;
use App\Services\Stats\OpenOrderReservations;
use App\Support\Stats\ForecastRegeneration;
use App\Support\Stats\MaterialReservation;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;

/**
 * Nachbestellung & Lagerprognose: per raw material and packaging item, the
 * live stock from the ledger against the nightly usage rate and what open
 * orders still need, in grams or pieces.
 */
class Reorder extends TableWidget
{
    public int $extrapolateMonths = 3;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Nachbestellung & Lagerprognose')
            ->description('Welche Rohstoffe und Verpackungen bald leer sind, inkl. verkaufter, noch nicht abgefüllter Bestellungen.')
            ->records(fn ($sortColumn, $sortDirection, $search) => $this->records($sortColumn, $sortDirection, $search))
            ->headerActions([
                $this->regenerateStatsAction(),
            ])
            ->columnManager(false)
            ->searchable(false)
            ->paginated([12, 20, 25, 50, 100, 'all'])
            ->defaultPaginationPageOption(15)
            ->columns([
                TextColumn::make('name')
                    ->label('Artikel')
                    ->state(fn (Item $record): string => $record->displayName())
                    ->description(fn (Item $record): ?string => $record->isPackaging() ? 'Verpackung' : null)
                    ->searchable()
                    ->weight('bold'),

                TextColumn::make('estimatedDepletionDate')
                    ->label('Leer ab')
                    ->badge()
                    ->size(TextSize::Large)
                    ->state(fn (Item $record) => $this->depletionDate($record)?->toIso8601String())
                    ->formatStateUsing(function ($state, Item $record) {
                        if ($this->shortfall($record) > 0) {
                            return 'Reicht nicht';
                        }
                        if (! $state) {
                            return 'Unbekannt';
                        }
                        $date = Carbon::parse($state);

                        if ($date->year > 3000) {
                            return 'Nie';
                        }

                        return $date->isAfter(today()) ? $date->format('d.m.Y') : 'Leer';
                    })
                    ->tooltip(fn (Item $record): ?string => $this->shortfall($record) > 0
                        ? 'Der Bestand reicht nicht für die offenen Bestellungen.'
                        : null)
                    ->color(fn (Item $record) => $this->getStockColor($record))
                    ->sortable(),

                SparklineColumn::make('stock_history')
                    ->label('Verlauf (1 Jahr)')
                    ->getStateUsing(fn (Item $record) => $this->forecastFor($record)?->stock()->lastWeeks(52)->toChartArray() ?? [])
                    ->threshold(fn (Item $record) => ($this->forecastFor($record)?->avg_daily_usage ?? 0) * 30),

                TextColumn::make('currentStock')
                    ->label('Bestand')
                    ->size(TextSize::Large)
                    ->formatStateUsing(fn ($state, Item $record): string => $this->formatQuantity($record, (float) $state))
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->state(fn (Item $record) => $this->stockFor($record)->total())
                    ->color(fn (Item $record) => $this->getStockColor($record))
                    ->sortable(),

                TextColumn::make('reserved')
                    ->label('Für Bestellungen')
                    ->formatStateUsing(fn ($state, Item $record): string => $this->formatQuantity($record, (float) $state))
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->placeholder('—')
                    ->color(fn (Item $record): string => $this->shortfall($record) > 0 ? 'danger' : 'gray')
                    ->state(fn (Item $record): ?float => $this->reservationFor($record)->isEmpty() ? null : $this->reservationFor($record)->grams)
                    ->description(fn (Item $record): ?string => $this->shortfall($record) > 0
                        ? $this->formatQuantity($record, $this->shortfall($record)).' fehlen'
                        : null)
                    ->tooltip(fn (Item $record): ?string => $this->reservationTooltip($record, $this->reservationFor($record)))
                    ->sortable(),

                TextColumn::make('averageDailyUsage')
                    ->label('Ø Tag')
                    ->formatStateUsing(fn ($state, Item $record): string => $this->formatQuantity($record, (float) $state))
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->tooltip('Durchschnitt aller verfügbaren Daten')
                    ->state(fn (Item $record) => $this->forecastFor($record)?->avg_daily_usage ?? 0.0)
                    ->sortable(),

                TextColumn::make('averageWeeklyUsage')
                    ->label('Ø Woche')
                    ->formatStateUsing(fn ($state, Item $record): string => $this->formatQuantity($record, (float) $state))
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->toggleable(true, true)
                    ->state(fn (Item $record) => $this->forecastFor($record)?->avg_weekly_usage ?? 0.0)
                    ->sortable(),

                TextColumn::make('averageMonthlyUsage')
                    ->label('Ø Monat')
                    ->formatStateUsing(fn ($state, Item $record): string => $this->formatQuantity($record, (float) $state))
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->toggleable()
                    ->state(fn (Item $record) => $this->forecastFor($record)?->avg_monthly_usage ?? 0.0)
                    ->sortable(),

                TextColumn::make('totalUsage')
                    ->label('Gesamt')
                    ->formatStateUsing(fn ($state, Item $record): string => $this->formatQuantity($record, (float) $state))
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->toggleable()
                    ->state(fn (Item $record) => $this->forecastFor($record)?->total_usage ?? 0.0)
                    ->sortable(),
            ]);
    }

    /**
     * Rebuilds the forecasts on demand. While a run (manual or the nightly
     * one) is in progress the button is swapped for a live progress bar.
     */
    protected function regenerateStatsAction(): Action
    {
        return Action::make('regenerateStats')
            ->label('Neu berechnen')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            // Resolved at render time, not when the table is built: the click
            // that queues the run happens after the table was configured.
            ->defaultView(fn (): string => ForecastRegeneration::isRunning()
                ? 'filament.widgets.reorder.stats-progress'
                : Action::BUTTON_VIEW)
            ->action(function (): void {
                if (ForecastRegeneration::isRunning()) {
                    return;
                }

                ForecastRegeneration::queue();
                RegenerateItemForecasts::dispatch();
            });
    }

    /**
     * Re-render with the fresh stats once the progress bar reports the run finished.
     */
    #[On(ForecastProgress::FINISHED_EVENT)]
    public function refreshAfterStatsRegenerated(): void
    {
        $this->flushCachedTableRecords();
    }

    public function records(?string $sortColumn, ?string $sortDirection, ?string $search): LengthAwarePaginator
    {
        $allRecords = Item::query()->stockable()->get()
            ->when(filled($search), fn (Collection $items) => $items->filter(
                fn (Item $item): bool => str_contains(mb_strtolower($item->displayName()), mb_strtolower((string) $search))
            ));

        $sorted = $allRecords->sortBy(function (Item $item) use ($sortDirection, $sortColumn) {
            $forecast = $this->forecastFor($item);

            return match ($sortColumn) {
                // Materials short for open orders all deplete "today"; the bigger shortfall comes first.
                'estimatedDepletionDate' => ($this->depletionDate($item)?->timestamp ?? ($sortDirection === 'asc' ? 9999999999 : 0)) - $this->shortfall($item),
                'reserved' => $this->reservationFor($item)->grams,
                'currentStock' => $this->stockFor($item)->total(),
                'averageDailyUsage' => $forecast?->avg_daily_usage ?? 0,
                'averageWeeklyUsage' => $forecast?->avg_weekly_usage ?? 0,
                'averageMonthlyUsage' => $forecast?->avg_monthly_usage ?? 0,
                'totalUsage' => $forecast?->total_usage ?? 0,
                'name' => $item->displayName(),
                default => ($this->depletionDate($item)?->timestamp ?? 9999999999) - $this->shortfall($item),
            };
        }, descending: $sortDirection === 'desc');

        $perPage = $this->getTableRecordsPerPage() === 'all' ? $allRecords->count() : $this->getTableRecordsPerPage();
        $perPage = $perPage ?: $this->getDefaultTableRecordsPerPageSelectOption();
        $currentPage = LengthAwarePaginator::resolveCurrentPage();

        $currentItems = $sorted->slice(($currentPage - 1) * $perPage, $perPage)->values();

        return new LengthAwarePaginator(
            $currentItems,
            $sorted->count(),
            $perPage,
            $currentPage,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );
    }

    /**
     * Materials promised to open orders, loaded once per request and shared by
     * every column and the sort.
     *
     * @var Collection<int, MaterialReservation>|null
     */
    protected ?Collection $reservations = null;

    /**
     * Live ledger stock of every material, loaded once per request.
     *
     * @var Collection<int, ItemStock>|null
     */
    protected ?Collection $stock = null;

    /**
     * Stored forecasts of every material, loaded once per request.
     *
     * @var Collection<int, ItemForecast>|null
     */
    protected ?Collection $forecasts = null;

    protected function forecastFor(Item $item): ?ItemForecast
    {
        $this->forecasts ??= ItemForecast::query()->get()->keyBy('item_id');

        return $this->forecasts->get($item->id);
    }

    protected function reservationFor(Item $item): MaterialReservation
    {
        $this->reservations ??= app(OpenOrderReservations::class)->perItem();

        return $this->reservations->get($item->id) ?? new MaterialReservation;
    }

    protected function stockFor(Item $item): ItemStock
    {
        $this->stock ??= app(StockQuery::class)->onHandByItem();

        return $this->stock->get($item->id) ?? new ItemStock($item->id);
    }

    protected function depletionDate(Item $item): ?CarbonImmutable
    {
        $reserved = $this->reservationFor($item)->grams;
        $live = $this->stockFor($item)->total();

        return $this->forecastFor($item)?->depletionDateFor($live, $reserved)
            ?? ($reserved > 0 && $live <= $reserved ? CarbonImmutable::today() : null);
    }

    /**
     * Grams the open orders need beyond what is in stock; 0 when stock covers them.
     */
    protected function shortfall(Item $item): float
    {
        return max($this->reservationFor($item)->grams - $this->stockFor($item)->total(), 0);
    }

    /**
     * The item's quantity in its base unit: grams with one decimal, pieces whole.
     */
    protected function formatQuantity(Item $item, float $quantity): string
    {
        return $item->base_unit === UnitOfMeasure::Piece
            ? number_format($quantity, 0, '.', ',').' Stk.'
            : number_format($quantity, 1, '.', ',').' g';
    }

    protected function reservationTooltip(Item $item, MaterialReservation $reservation): ?string
    {
        if ($reservation->isEmpty()) {
            return null;
        }

        return collect($reservation->lines)
            ->map(fn (array $line): string => "{$line['variant']}: {$line['missing']} Stk. → ".$this->formatQuantity($item, $line['grams']))
            ->prepend('Verkauft, aber noch nicht abgefüllt:')
            ->implode("\n");
    }

    protected function getStockColor(Item $item): string
    {
        $currentStock = $this->stockFor($item)->total() - $this->reservationFor($item)->grams;

        if ($currentStock <= 0 && ! $this->reservationFor($item)->isEmpty()) {
            return 'danger';
        }

        $avgDaily = $this->forecastFor($item)?->avg_daily_usage ?? 0.0;

        // Handle edge case: If we never use it, it technically lasts forever (Green)
        if ($avgDaily <= 0) {
            return 'success';
        }

        // Calculate how many days of stock we have left
        $daysRemaining = $currentStock / $avgDaily;

        // MATCHING LOGIC:
        // 0 - 7 Days   -> Red (Critical)
        // 7 - 30 Days  -> Orange (Below Threshold)
        // > 30 Days    -> Green (Safe)

        if ($daysRemaining <= 7) {
            return 'danger';
        }
        if ($daysRemaining <= 30) {
            return 'warning';
        }

        return 'success';
    }
}

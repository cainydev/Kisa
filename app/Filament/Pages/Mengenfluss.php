<?php

namespace App\Filament\Pages;

use App\Domain\Reporting\DTOs\MassBalanceRow;
use App\Domain\Reporting\Services\MassBalanceReport;
use App\Enums\NavigationGroup;
use App\Support\PrintPdf;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Mengenflussrechnung / Warenstrombilanz.
 *
 * Per raw material over an optional period, straight from the stock ledger:
 * Anfangsbestand + Zugänge − Verbrauch − Verluste ± Korrekturen = Endbestand.
 * Materials where more left than was justified, or stock appeared through
 * corrections alone, are flagged — the mass-balance check an organic
 * inspector runs.
 */
class Mengenfluss extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    protected static ?string $navigationLabel = 'Mengenfluss';

    protected static ?string $title = 'Mengenflussrechnung';

    protected static string|null|UnitEnum $navigationGroup = NavigationGroup::Overview;

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.mengenfluss';

    #[Url]
    public ?string $dateFrom = null;

    #[Url]
    public ?string $dateTo = null;

    #[Url]
    public bool $onlyIssues = false;

    /**
     * @var Collection<int, array<string, mixed>>|null
     */
    protected ?Collection $rowCache = null;

    /**
     * @var array<string, float|int>|null
     */
    protected ?array $totalsCache = null;

    public function filterAction(): Action
    {
        return Action::make('filter')
            ->label($this->hasRange() ? $this->rangeLabel() : 'Zeitraum wählen')
            ->icon('heroicon-m-calendar-days')
            ->color($this->hasRange() ? 'gray' : 'primary')
            ->fillForm([
                'dateFrom' => $this->dateFrom,
                'dateTo' => $this->dateTo,
            ])
            ->schema([
                DatePicker::make('dateFrom')
                    ->label('Von')
                    ->native(false)
                    ->displayFormat('d.m.Y'),
                DatePicker::make('dateTo')
                    ->label('Bis')
                    ->native(false)
                    ->displayFormat('d.m.Y'),
            ])
            ->modalHeading('Zeitraum eingrenzen')
            ->modalSubmitActionLabel('Anzeigen')
            ->modalWidth('md')
            ->action(function (array $data): void {
                $this->dateFrom = $data['dateFrom'] ?: null;
                $this->dateTo = $data['dateTo'] ?: null;
                $this->flush();
            });
    }

    public function printAction(): Action
    {
        return Action::make('print')
            ->label('Drucken')
            ->icon('heroicon-m-printer')
            ->color('gray')
            ->outlined()
            ->action(function () {
                $pdf = PrintPdf::fromView('print.mengenfluss', [
                    'business' => config('business'),
                    'dateFrom' => $this->dateFrom,
                    'dateTo' => $this->dateTo,
                    'printedAt' => now(),
                    'rows' => $this->rows(),
                    'totals' => $this->totals(),
                ]);

                return response()->streamDownload(
                    fn () => print ($pdf),
                    'mengenfluss-'.now()->format('Ymd-Hi').'.pdf',
                    ['Content-Type' => 'application/pdf'],
                );
            });
    }

    public function clearAction(): Action
    {
        return Action::make('clear')
            ->label('Zurücksetzen')
            ->icon('heroicon-m-x-mark')
            ->color('gray')
            ->link()
            ->visible($this->hasRange())
            ->action(function (): void {
                $this->reset(['dateFrom', 'dateTo']);
                $this->flush();
            });
    }

    public function toggleIssues(): void
    {
        $this->onlyIssues = ! $this->onlyIssues;
    }

    public function hasRange(): bool
    {
        return filled($this->dateFrom) || filled($this->dateTo);
    }

    public function rangeLabel(): string
    {
        $from = $this->dateFrom ? Carbon::parse($this->dateFrom)->format('d.m.Y') : '…';
        $to = $this->dateTo ? Carbon::parse($this->dateTo)->format('d.m.Y') : '…';

        return "{$from} – {$to}";
    }

    /**
     * All balance rows for the period (unfiltered by the issues toggle),
     * computed once per request.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected function allRows(): Collection
    {
        return $this->rowCache ??= MassBalanceReport::between($this->dateFrom, $this->dateTo)
            ->rows()
            ->map(fn (MassBalanceRow $row): array => $row->toArray());
    }

    /**
     * Rows for display, honouring the "nur Auffälligkeiten" toggle.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(): Collection
    {
        return $this->onlyIssues
            ? $this->allRows()->where('plausible', false)->values()
            : $this->allRows();
    }

    /**
     * @return array<string, float|int>
     */
    public function totals(): array
    {
        return $this->totalsCache ??= [
            'items' => $this->allRows()->count(),
            ...collect(['opening', 'receipts', 'consumption', 'losses', 'adjustments', 'closing'])
                ->mapWithKeys(fn (string $key): array => [$key => round($this->allRows()->sum($key), 3)])
                ->all(),
            'implausible' => $this->allRows()->where('plausible', false)->count(),
        ];
    }

    protected function flush(): void
    {
        $this->rowCache = null;
        $this->totalsCache = null;
        $this->resetTable();
    }

    /**
     * Format grams as a compact kg string for display.
     */
    public function kg(float|int $grams): string
    {
        return Number::kilos($grams, 1);
    }

    public function table(Table $table): Table
    {
        $quantity = fn (string $name, string $label): TextColumn => TextColumn::make($name)
            ->label($label)
            ->alignEnd()
            ->sortable()
            ->formatStateUsing(fn ($state) => $this->kg((float) $state))
            ->color('gray');

        return $table
            ->records(function (int $page, int $recordsPerPage, ?string $sortColumn, ?string $sortDirection, ?string $search): LengthAwarePaginator {
                $rows = $this->rows();

                if (filled($search)) {
                    $needle = Str::lower($search);
                    $rows = $rows->filter(fn (array $r) => str_contains(Str::lower($r['item']), $needle));
                }

                if ($sortColumn) {
                    $rows = $sortDirection === 'desc'
                        ? $rows->sortByDesc($sortColumn)
                        : $rows->sortBy($sortColumn);
                }

                $rows = $rows->values();

                return new LengthAwarePaginator(
                    $rows->forPage($page, $recordsPerPage)->all(),
                    total: $rows->count(),
                    perPage: $recordsPerPage,
                    currentPage: $page,
                );
            })
            ->defaultSort('receipts', 'desc')
            ->paginationPageOptions([25, 50, 100])
            ->recordClasses(fn (array $record) => $record['plausible'] ? null : 'fi-mengenfluss-flagged')
            ->columns([
                TextColumn::make('item')
                    ->label('Rohstoff')
                    ->weight('medium')
                    ->searchable()
                    ->sortable()
                    ->icon(fn (array $record) => $record['plausible'] ? null : 'heroicon-m-exclamation-triangle')
                    ->iconColor('danger')
                    ->tooltip(fn (array $record): ?string => $record['anomalies'] === [] ? null : implode("\n", $record['anomalies'])),

                $quantity('opening', 'Anfangsbestand'),
                $quantity('receipts', 'Zugänge'),
                $quantity('consumption', 'Verbrauch'),
                $quantity('losses', 'Verluste'),

                TextColumn::make('adjustments')
                    ->label('Korrekturen')
                    ->alignEnd()
                    ->sortable()
                    ->formatStateUsing(fn ($state) => ((float) $state > 0 ? '+' : ((float) $state < 0 ? '−' : '')).$this->kg(abs((float) $state)))
                    ->color(fn (array $record): string => $record['adjustments'] > MassBalanceRow::TOLERANCE ? 'danger' : 'gray'),

                TextColumn::make('closing')
                    ->label('Endbestand')
                    ->alignEnd()
                    ->sortable()
                    ->weight('semibold')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $this->kg((float) $state))
                    ->color(fn (array $record) => $record['plausible'] ? 'success' : 'danger'),
            ])
            ->recordActions([
                Action::make('trace')
                    ->label('Warenweg')
                    ->icon('heroicon-m-magnifying-glass-circle')
                    ->color('gray')
                    ->url(fn (array $record): string => Warenweg::getUrl([
                        'type' => 'item',
                        'entityId' => $record['item_id'],
                        'dateFrom' => $this->dateFrom,
                        'dateTo' => $this->dateTo,
                    ])),
            ])
            ->emptyStateHeading('Keine Bewegungen im gewählten Zeitraum')
            ->emptyStateIcon('heroicon-o-scale');
    }
}

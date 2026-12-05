<?php

namespace App\Filament\Widgets;

use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Reporting\Services\OperationalStatusReport;
use App\Filament\Pages\DashboardReorder;
use App\Filament\Resources\Items\ItemResource;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Number;

/**
 * Als Nächstes knapp: the five raw materials or packaging items that run out
 * first, however far off that is, with their live stock, linking to the full
 * reorder table.
 */
class CriticalReorderWidget extends TableWidget
{
    public const LIMIT = 5;

    /** Look this far ahead, so the list is rarely empty. */
    public const HORIZON_DAYS = 365;

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    protected static ?int $sort = 3;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Als Nächstes knapp')
            ->records(fn (): array => collect(app(OperationalStatusReport::class)->criticalItems(self::LIMIT, self::HORIZON_DAYS))
                ->keyBy('item_id')
                ->all())
            ->recordUrl(fn (array $record): string => ItemResource::getUrl('edit', ['record' => $record['item_id']]))
            ->columns([
                TextColumn::make('name')
                    ->label('Artikel')
                    ->weight('medium'),
                TextColumn::make('depletion')
                    ->label('Leer ab')
                    ->badge()
                    ->state(fn (array $record): string => $this->depletionLabel($record))
                    ->color(fn (array $record): string => $this->depletionColor($record))
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('stock')
                    ->label('Bestand')
                    ->alignEnd()
                    ->state(fn (array $record): string => $this->formatStock($record))
                    ->description(fn (array $record): ?string => $record['shortfall'] > 0
                        ? $record['unit']->format($record['shortfall']).' fehlen'
                        : null)
                    ->extraAttributes(['class' => 'tabular-nums']),
            ])
            ->headerActions([
                Action::make('all')
                    ->label('Alle')
                    ->link()
                    ->icon('heroicon-m-arrow-right')
                    ->iconPosition(IconPosition::After)
                    ->url(DashboardReorder::getUrl()),
            ])
            ->paginated(false)
            ->emptyStateHeading('Nichts wird in absehbarer Zeit knapp')
            ->emptyStateDescription('Für eine Prognose braucht es Verbrauchsdaten.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }

    /**
     * Same wording as the reorder table: short for open orders, already
     * empty, or the date it runs out.
     *
     * @param  array{shortfall: float, depletion: ?CarbonImmutable}  $record
     */
    protected function depletionLabel(array $record): string
    {
        return match (true) {
            $record['shortfall'] > 0 => 'Reicht nicht',
            $record['depletion'] === null => 'Unbekannt',
            ! $record['depletion']->isAfter(today()) => 'Leer',
            default => $record['depletion']->format('d.m.Y'),
        };
    }

    /**
     * Same thresholds as the reorder table: a week or less is critical, a
     * month or less needs ordering soon, anything later is fine.
     *
     * @param  array{shortfall: float, depletion: ?CarbonImmutable}  $record
     */
    protected function depletionColor(array $record): string
    {
        if ($record['shortfall'] > 0 || $record['depletion'] === null) {
            return 'danger';
        }

        $days = today()->diffInDays($record['depletion'], false);

        return match (true) {
            $days <= 7 => 'danger',
            $days <= 30 => 'warning',
            default => 'success',
        };
    }

    /**
     * Pieces as pieces, grams up to a kilogram, then kilograms.
     *
     * @param  array{unit: UnitOfMeasure, stock: float}  $record
     */
    protected function formatStock(array $record): string
    {
        if ($record['unit'] === UnitOfMeasure::Gram && $record['stock'] >= 1000) {
            return Number::format($record['stock'] / 1000, maxPrecision: 1, locale: app()->getLocale()).' kg';
        }

        return $record['unit']->format($record['stock']);
    }
}

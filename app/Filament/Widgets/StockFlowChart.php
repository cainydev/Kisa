<?php

namespace App\Filament\Widgets;

use App\Domain\Reporting\Services\DashboardMetrics;
use Filament\Widgets\ChartWidget;

/**
 * Verbrauch & Eingang: kilograms of raw material drawn into production
 * against kilograms received, per week, straight from the stock ledger.
 */
class StockFlowChart extends ChartWidget
{
    public const WEEKS = 8;

    protected ?string $heading = 'Verbrauch & Eingang (8 Wochen)';

    protected ?string $description = 'Rohstoffe in kg pro Woche';

    protected string $color = 'primary';

    protected ?string $maxHeight = '260px';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    protected static ?int $sort = 5;

    protected function getData(): array
    {
        $flow = app(DashboardMetrics::class)->stockFlow(self::WEEKS);
        $kilos = fn (array $grams): array => array_map(fn (float $value): float => round($value / 1000, 1), $grams);

        return [
            'datasets' => [
                [
                    'label' => 'Verbrauch',
                    'data' => $kilos($flow['consumption']),
                ],
                [
                    'label' => 'Eingang',
                    'data' => $kilos($flow['receipts']),
                    'backgroundColor' => 'rgba(148, 163, 184, 0.45)',
                    'borderColor' => 'rgba(148, 163, 184, 0.9)',
                ],
            ],
            'labels' => $flow['labels'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => true, 'position' => 'bottom']],
            'scales' => [
                'x' => ['grid' => ['display' => false]],
                'y' => ['beginAtZero' => true],
            ],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}

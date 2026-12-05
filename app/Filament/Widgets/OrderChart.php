<?php

namespace App\Filament\Widgets;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;

/**
 * Bestellungen (14 Tage): orders per day, in the panel's primary color.
 */
class OrderChart extends ChartWidget
{
    public const DAYS = 14;

    protected ?string $heading = 'Bestellungen (14 Tage)';

    protected string $color = 'primary';

    protected ?string $maxHeight = '260px';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    protected static ?int $sort = 4;

    protected function getData(): array
    {
        $today = CarbonImmutable::today();
        $days = collect(range(self::DAYS - 1, 0))->map(fn (int $ago): CarbonImmutable => $today->subDays($ago));

        $perDay = Order::query()
            ->where('date', '>=', $days->first()->toDateTimeString())
            ->selectRaw('DATE(date) as day, COUNT(*) as orders')
            ->groupBy('day')
            ->toBase()
            ->pluck('orders', 'day');

        return [
            'datasets' => [
                [
                    'label' => 'Bestellungen',
                    'data' => $days->map(fn (CarbonImmutable $day): int => (int) $perDay->get($day->toDateString(), 0))->all(),
                ],
            ],
            'labels' => $days->map(fn (CarbonImmutable $day): string => $day->format('d.m.'))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => [
                'x' => ['grid' => ['display' => false]],
                'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
            ],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}

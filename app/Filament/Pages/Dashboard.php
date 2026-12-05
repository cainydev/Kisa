<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Filament\Resources\Deliveries\DeliveryResource;
use App\Filament\Widgets\CriticalReorderWidget;
use App\Filament\Widgets\DailyPulseWidget;
use App\Filament\Widgets\OpenProductionRunsWidget;
use App\Filament\Widgets\OrderChart;
use App\Filament\Widgets\StockFlowChart;
use Filament\Actions\Action;
use UnitEnum;

/**
 * Übersicht: the day's pulse first, then what is in production and what runs
 * out next, then the order and stock trends — and one click to the three
 * things work usually starts with.
 */
class Dashboard extends \Filament\Pages\Dashboard
{
    protected static string $routePath = 'dashboard';

    protected static ?string $title = 'Übersicht';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Overview;

    /**
     * Oberfränkische Begrüßung je nach Tageszeit.
     */
    public function getHeading(): string
    {
        $time = now()->format('H:i');
        $name = auth()->user()?->name;

        $greeting = match (true) {
            $time < '10:00' => 'Guddn Moarn',
            $time < '14:00' => 'Guddn Dog',
            $time < '18:00' => 'Guddn Namiddach',
            default => 'Guddn Omd',
        };

        return "{$greeting}, {$name}!";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newDelivery')
                ->label('Neue Lieferung')
                ->icon('heroicon-m-plus')
                ->url(DeliveryResource::getUrl('create')),
            Action::make('planProduction')
                ->label('Abfüllung planen')
                ->icon('heroicon-m-beaker')
                ->color('gray')
                ->url(DashboardBottles::getUrl()),
            Action::make('stocktake')
                ->label('Inventur')
                ->icon('heroicon-m-clipboard-document-check')
                ->color('gray')
                ->url(Inventur::getUrl()),
        ];
    }

    public function getColumns(): int|array
    {
        return ['default' => 1, 'lg' => 2];
    }

    public function getWidgets(): array
    {
        return [
            DailyPulseWidget::make(),
            OpenProductionRunsWidget::make(),
            CriticalReorderWidget::make(),
            OrderChart::make(),
            StockFlowChart::make(),
        ];
    }
}

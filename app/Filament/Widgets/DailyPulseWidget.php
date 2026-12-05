<?php

namespace App\Filament\Widgets;

use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Reporting\Services\DashboardMetrics;
use App\Domain\Reporting\Services\OperationalStatusReport;
use App\Domain\Stock\Enums\LotStatus;
use App\Filament\Pages\DashboardBottles;
use App\Filament\Resources\Bottles\BottleResource;
use App\Filament\Resources\Containers\ContainerResource;
use App\Filament\Resources\Deliveries\DeliveryResource;
use App\Services\Production\ProductionPlan;
use App\Services\Production\ProductionPlanner;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * The dashboard's top row: open orders, what still has to be produced,
 * this week's production, and the single most important stock hint.
 * Always four stats, so the row never looks half empty.
 */
class DailyPulseWidget extends StatsOverviewWidget
{
    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected function getColumns(): int|array|null
    {
        return ['md' => 2, 'xl' => 4];
    }

    /**
     * @return list<Stat>
     */
    protected function getStats(): array
    {
        return [
            $this->openOrdersStat(),
            $this->toProduceStat(),
            $this->productionStat(),
            $this->attentionStat(),
        ];
    }

    protected function openOrdersStat(): Stat
    {
        $orders = app(DashboardMetrics::class)->openOrders();

        return Stat::make('Offene Bestellungen', $orders['orders'])
            ->description($orders['orders'] === 0 ? 'Alles versendet' : "{$orders['positions']} Positionen")
            ->descriptionIcon('heroicon-m-shopping-cart')
            ->chart($orders['daily'])
            ->color($orders['orders'] > 0 ? 'primary' : 'gray')
            ->url(DashboardBottles::getUrl());
    }

    protected function toProduceStat(): Stat
    {
        /** @var Collection<int, array{per_variant_materials: iterable<float>}> $rows */
        $rows = app(ProductionPlanner::class)->plan(ProductionPlan::default());

        if ($rows->isEmpty()) {
            return Stat::make('Abzufüllen', 'Alles gedeckt')
                ->description('Kein Produkt ist knapp')
                ->descriptionIcon('heroicon-m-check-circle')
                ->color('success')
                ->url(DashboardBottles::getUrl());
        }

        $grams = $rows->sum(fn (array $row): float => collect($row['per_variant_materials'])->sum());

        return Stat::make('Abzufüllen', $rows->count().' '.($rows->count() === 1 ? 'Variante' : 'Varianten'))
            ->description('ca. '.$this->kilos($grams).' Rohstoffbedarf')
            ->descriptionIcon('heroicon-m-beaker')
            ->color('warning')
            ->url(DashboardBottles::getUrl());
    }

    protected function productionStat(): Stat
    {
        $production = app(DashboardMetrics::class)->production();
        $previous = $production['previous_grams'];
        $change = $previous > 0 ? (int) round(($production['grams'] - $previous) / $previous * 100) : null;

        return Stat::make('Produktion (7 Tage)', $this->kilos($production['grams']))
            ->description($production['batches'].' '.($production['batches'] === 1 ? 'Charge' : 'Chargen')
                .($change !== null ? ' · '.($change >= 0 ? '+' : '−').abs($change).' % zur Vorwoche' : ''))
            ->descriptionIcon($change !== null && $change < 0 ? 'heroicon-m-arrow-trending-down' : 'heroicon-m-arrow-trending-up')
            ->chart($production['daily'])
            ->color('info')
            ->url(BottleResource::getUrl('index'));
    }

    /**
     * Real blockers first (Billbee, blocked lots, inspections), then best-
     * before hints in a calm gray, otherwise all good.
     */
    protected function attentionStat(): Stat
    {
        $report = app(OperationalStatusReport::class);
        $uploads = collect($report->failedUploads());
        $quarantine = $report->quarantine();
        $expiring = collect($report->expiringContainers());
        $expired = $expiring->where('expired', true)->count();
        $soon = $expiring->count() - $expired;
        $blockers = $uploads->count() + $quarantine['blocked_lots'] + $quarantine['awaiting_inspection'];
        $mhdCount = $expiring->count();

        $summary = implode(' · ', array_filter([
            $uploads->isNotEmpty() ? $uploads->count().' Billbee' : null,
            $quarantine['blocked_lots'] > 0 ? "{$quarantine['blocked_lots']} gesperrt" : null,
            $quarantine['awaiting_inspection'] > 0 ? "{$quarantine['awaiting_inspection']} in Prüfung" : null,
            $expired > 0 ? "{$expired} MHD abgelaufen" : null,
            $soon > 0 ? "{$soon} MHD bald" : null,
        ]));

        $uploadRunId = ($uploads->firstWhere('status', OutboxStatus::NeedsReview) ?? $uploads->first())['bottle_id'] ?? null;

        $value = match (true) {
            $blockers > 0 => $blockers.' '.($blockers === 1 ? 'Problem' : 'Probleme'),
            $mhdCount > 0 => $mhdCount.' '.($mhdCount === 1 ? 'Hinweis' : 'Hinweise'),
            default => 'Alles im grünen Bereich',
        };

        $stat = Stat::make('Lager & Hinweise', $value)
            ->description($blockers + $mhdCount === 0 ? 'Keine offenen Hinweise' : $summary);

        return match (true) {
            $uploads->isNotEmpty() => $stat
                ->descriptionIcon('heroicon-m-cloud-arrow-up')
                ->color('danger')
                ->url($uploadRunId !== null
                    ? BottleResource::getUrl('recipes', ['record' => $uploadRunId])
                    : BottleResource::getUrl('index')),
            $quarantine['blocked_lots'] > 0 => $stat
                ->descriptionIcon('heroicon-m-lock-closed')
                ->color('danger')
                ->url(ContainerResource::getUrl('index', ['filters' => ['lot_status' => ['value' => LotStatus::Blocked->value]]])),
            $quarantine['awaiting_inspection'] > 0 => $stat
                ->descriptionIcon('heroicon-m-clipboard-document-check')
                ->color('warning')
                ->url(count($quarantine['delivery_ids']) === 1
                    ? DeliveryResource::getUrl('edit', ['record' => $quarantine['delivery_ids'][0]])
                    : DeliveryResource::getUrl('index', ['filters' => ['awaiting_inspection' => ['value' => true]]])),
            $expiring->isNotEmpty() => $stat
                ->descriptionIcon('heroicon-m-calendar')
                ->color('gray')
                ->url(ContainerResource::getUrl('index', ['filters' => ['expiry' => ['value' => $expired > 0 ? 'expired' : 'soon']]])),
            default => $stat
                ->descriptionIcon('heroicon-m-check-circle')
                ->color('success'),
        };
    }

    protected function kilos(float $grams): string
    {
        return Number::format($grams / 1000, precision: 1, locale: app()->getLocale()).' kg';
    }
}

<?php

namespace App\Filament\Widgets;

use App\Domain\Reporting\Services\OperationalStatusReport;
use App\Filament\Pages\DashboardBottles;
use App\Filament\Resources\Bottles\BottleResource;
use App\Models\Bottle;
use Filament\Actions\Action;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Aktive Abfüllungen: the five newest runs with batches still to post, one
 * line each, with their progress and a direct way into the recipes screen.
 */
class OpenProductionRunsWidget extends TableWidget
{
    public const LIMIT = 5;

    /** Product names shown before the rest collapse into "+n". */
    public const VISIBLE_PRODUCTS = 2;

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    protected static ?int $sort = 2;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Aktive Abfüllungen')
            ->query(fn () => OperationalStatusReport::openRunsQuery()->limit(self::LIMIT))
            ->paginated(false)
            ->columns([
                TextColumn::make('date')
                    ->label('Datum')
                    ->date('d.m.Y')
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('description')
                    ->label('Produkte')
                    ->state(fn (Bottle $record): ?string => $this->shortProducts($record))
                    ->tooltip(fn (Bottle $record): ?string => $record->displayDescription())
                    ->placeholder('—'),
                TextColumn::make('progress')
                    ->label('Gebucht')
                    ->badge()
                    ->state(fn (Bottle $record): string => "{$record->posted_batches}/{$record->total_batches}")
                    ->color(fn (Bottle $record): string => $record->posted_batches > 0 ? 'info' : 'gray')
                    ->extraAttributes(['class' => 'tabular-nums']),
            ])
            ->recordActions([
                Action::make('recipes')
                    ->label('Rezepte')
                    ->button()
                    ->color('gray')
                    ->url(fn (Bottle $record): string => BottleResource::getUrl('recipes', ['record' => $record])),
            ])
            ->headerActions([
                Action::make('all')
                    ->label('Alle')
                    ->link()
                    ->icon('heroicon-m-arrow-right')
                    ->iconPosition(IconPosition::After)
                    ->url(BottleResource::getUrl('index')),
            ])
            ->emptyStateHeading('Keine offenen Abfüllungen')
            ->emptyStateIcon('heroicon-o-beaker')
            ->emptyStateActions([
                Action::make('plan')
                    ->label('Notwendige Abfüllungen')
                    ->link()
                    ->url(DashboardBottles::getUrl()),
            ]);
    }

    /**
     * "Product A, Product B +5": one line however many products the run has.
     */
    protected function shortProducts(Bottle $run): ?string
    {
        $names = collect(explode(', ', (string) $run->displayDescription()))->filter()->values();

        if ($names->isEmpty()) {
            return null;
        }

        $rest = $names->count() - self::VISIBLE_PRODUCTS;

        return $names->take(self::VISIBLE_PRODUCTS)->implode(', ').($rest > 0 ? " +{$rest}" : '');
    }
}

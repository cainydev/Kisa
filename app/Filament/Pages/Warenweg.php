<?php

namespace App\Filament\Pages;

use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Traceability\DTOs\TraceQuery;
use App\Domain\Traceability\Services\AuditDocumentPresenter;
use App\Domain\Traceability\Services\TraceabilityGraphBuilder;
use App\Enums\NavigationGroup;
use App\Filament\Resources\Bottles\BottleResource;
use App\Filament\Resources\Containers\ContainerResource;
use App\Filament\Resources\Deliveries\DeliveryResource;
use App\Support\PrintPdf;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

/**
 * Audit-oriented traceability page ("Warenweg / Charge verfolgen").
 *
 * The operator picks what to look at — a lot number, or one material,
 * product, variant, delivery, supplier, container, batch or run — optionally
 * narrowed to a date range. The graph, the node details, the summary and the
 * PDF all come from the Traceability domain services; this page only holds
 * the selection (in the URL) and links nodes to their records.
 */
class Warenweg extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass-circle';

    protected static ?string $navigationLabel = 'Warenweg';

    protected static ?string $title = 'Warenweg verfolgen';

    protected static string|null|UnitEnum $navigationGroup = NavigationGroup::Overview;

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.warenweg';

    #[Url]
    public string $type = 'charge';

    #[Url]
    public ?string $charge = null;

    #[Url]
    public ?int $entityId = null;

    #[Url]
    public ?string $dateFrom = null;

    #[Url]
    public ?string $dateTo = null;

    /**
     * The graph of the current selection, built once per request.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $graphCache = null;

    public function mount(): void
    {
        // Older links using the earlier anchor names still open.
        $this->type = TraceQuery::normalizeType($this->type);
    }

    /**
     * @return array<string, string>
     */
    public static function typeLabels(): array
    {
        return AuditDocumentPresenter::typeLabels();
    }

    public function filterAction(): Action
    {
        return Action::make('filter')
            ->label($this->hasQuery() ? $this->activeLabel() : 'Auswählen')
            ->icon('heroicon-m-magnifying-glass')
            ->color($this->hasQuery() ? 'gray' : 'primary')
            ->fillForm([
                'type' => $this->type,
                'charge' => $this->charge,
                'entityId' => $this->entityId,
                'dateFrom' => $this->dateFrom,
                'dateTo' => $this->dateTo,
            ])
            ->schema([
                Select::make('type')
                    ->label('Suchen nach')
                    ->options(static::typeLabels())
                    ->default('charge')
                    ->selectablePlaceholder(false)
                    ->live()
                    ->afterStateUpdated(fn (callable $set) => $set('entityId', null)),

                TextInput::make('charge')
                    ->label('Chargennummer')
                    ->placeholder('z. B. 5858')
                    ->visible(fn (Get $get) => $get('type') === 'charge')
                    ->requiredIf('type', 'charge'),

                Select::make('entityId')
                    ->label(fn (Get $get) => static::typeLabels()[$get('type')] ?? 'Eintrag')
                    ->visible(fn (Get $get) => $get('type') !== 'charge')
                    ->searchable()
                    ->options(fn (Get $get) => $this->presenter()->searchEntities((string) $get('type'), ''))
                    ->getSearchResultsUsing(fn (Get $get, string $search) => $this->presenter()->searchEntities((string) $get('type'), $search))
                    ->getOptionLabelUsing(fn (Get $get, $value) => $this->presenter()->label(new TraceQuery((string) $get('type'), entityId: (int) $value)))
                    ->requiredUnless('type', 'charge'),

                DatePicker::make('dateFrom')
                    ->label('Von (optional)')
                    ->native(false)
                    ->displayFormat('d.m.Y'),

                DatePicker::make('dateTo')
                    ->label('Bis (optional)')
                    ->native(false)
                    ->displayFormat('d.m.Y'),
            ])
            ->modalHeading('Warenweg anzeigen')
            ->modalSubmitActionLabel('Anzeigen')
            ->modalWidth('lg')
            ->action(function (array $data): void {
                $this->type = TraceQuery::normalizeType($data['type']);
                $this->charge = $this->type === 'charge' ? trim((string) $data['charge']) : null;
                $this->entityId = $this->type === 'charge' ? null : (int) $data['entityId'];
                $this->dateFrom = $data['dateFrom'] ?: null;
                $this->dateTo = $data['dateTo'] ?: null;
                $this->graphCache = null;
            });
    }

    public function clearAction(): Action
    {
        return Action::make('clear')
            ->label('Zurücksetzen')
            ->icon('heroicon-m-x-mark')
            ->color('gray')
            ->link()
            ->visible($this->hasQuery())
            ->action(function (): void {
                $this->reset(['charge', 'entityId', 'dateFrom', 'dateTo']);
                $this->type = 'charge';
                $this->graphCache = null;
            });
    }

    /**
     * The printable audit document, rendered on the page so Filament shows the
     * action's spinner while it is generated.
     */
    public function printAction(): Action
    {
        return Action::make('print')
            ->label('Drucken')
            ->icon('heroicon-m-printer')
            ->color('gray')
            ->outlined()
            ->visible($this->hasQuery())
            ->action(function () {
                $pdf = PrintPdf::fromView('print.warenweg', [
                    'business' => config('business'),
                    'dateFrom' => $this->dateFrom,
                    'dateTo' => $this->dateTo,
                    'printedAt' => now(),
                    ...$this->presenter()->printData($this->query()),
                ]);

                return response()->streamDownload(
                    fn () => print ($pdf),
                    'warenweg-'.now()->format('Ymd-Hi').'.pdf',
                    ['Content-Type' => 'application/pdf'],
                );
            });
    }

    public function query(): TraceQuery
    {
        return new TraceQuery($this->type, $this->charge, $this->entityId, $this->dateFrom, $this->dateTo);
    }

    public function hasQuery(): bool
    {
        return $this->query()->hasSubject();
    }

    public function hasResult(): bool
    {
        return $this->hasQuery() && ! empty($this->buildGraph()['nodes']);
    }

    /**
     * Re-anchor the trace onto a node the user clicked in the graph.
     */
    public function traceNode(string $type, int $id): void
    {
        if ($type === 'charge' || ! in_array($type, TraceQuery::TYPES, true)) {
            return;
        }

        $this->type = $type;
        $this->entityId = $id;
        $this->charge = null;
        $this->graphCache = null;
    }

    /**
     * Human label for the current selection, e.g. "Gebinde: Material A · Charge 5858".
     */
    public function activeLabel(): string
    {
        $query = $this->query();

        if ($query->type === 'charge') {
            return "Charge: {$query->charge}";
        }

        return (static::typeLabels()[$query->type] ?? 'Auswahl').': '.$this->presenter()->label($query);
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, anchor: string|null}
     */
    public function buildGraph(): array
    {
        return $this->graphCache ??= app(TraceabilityGraphBuilder::class)->build($this->query());
    }

    /**
     * The detail of one clicked node, with a link to its record.
     *
     * @return array<string, mixed>|null
     */
    public function nodeDetail(string $nodeId): ?array
    {
        $detail = $this->presenter()->nodeDetail($nodeId);

        if ($detail === null) {
            return null;
        }

        [$type, $id] = explode(':', $nodeId, 2);

        return [...$detail, ...$this->recordLink($type, (int) $id)];
    }

    /**
     * @return array<string, mixed>
     */
    public function getAggregates(): array
    {
        return $this->presenter()->aggregates($this->buildGraph());
    }

    /**
     * @return array{url?: string, urlLabel?: string}
     */
    protected function recordLink(string $type, int $id): array
    {
        try {
            return match ($type) {
                'delivery' => ['url' => DeliveryResource::getUrl('edit', ['record' => $id]), 'urlLabel' => 'Zur Lieferung'],
                'container' => ['url' => ContainerResource::getUrl('edit', ['record' => $id]), 'urlLabel' => 'Zum Gebinde'],
                'run' => ['url' => BottleResource::getUrl('edit', ['record' => $id]), 'urlLabel' => 'Zur Abfüllung'],
                'batch' => ($runId = ProductionBatch::query()->whereKey($id)->value('bottle_id')) !== null
                    ? ['url' => BottleResource::getUrl('edit', ['record' => $runId]), 'urlLabel' => 'Zur Abfüllung']
                    : [],
                default => [],
            };
        } catch (Throwable) {
            return [];
        }
    }

    protected function presenter(): AuditDocumentPresenter
    {
        return app(AuditDocumentPresenter::class);
    }
}

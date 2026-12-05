<?php

namespace App\Filament\Pages;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Actions\PostStocktake;
use App\Domain\Stock\DTOs\StocktakeLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Domain\Stock\Support\Thousandths;
use App\Enums\NavigationGroup;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use UnitEnum;

/**
 * Inventur: count open containers (grams) and pooled packaging (pieces) on a
 * tablet, see each difference live, and book every deviation at once.
 *
 * Counts live in $counts keyed "c{container id}" / "p{item id}"; an empty
 * string means "not counted" and is never booked. Filtering, differences and
 * the summary run in the browser, so counting never waits on the server.
 */
class Inventur extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'Inventur';

    protected static ?string $title = 'Inventur';

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Stock;

    protected static ?int $navigationSort = 50;

    protected string $view = 'filament.pages.inventur';

    /**
     * @var array<string, string|null>
     */
    public array $counts = [];

    /**
     * Bumped after each booking so the counting UI starts fresh with the new stock.
     */
    public int $generation = 0;

    public function mount(): void
    {
        $this->resetCounts();
    }

    /**
     * Every open container with its live stock, by material then lot.
     *
     * @return list<array{key: string, id: int, item_id: int, item: string, specification: ?string, charge: string, supplier_id: ?int, supplier: ?string, bestbefore: ?string, expired: bool, lot_status: ?LotStatus, expected: float}>
     */
    #[Computed]
    public function containerRows(): array
    {
        $today = CarbonImmutable::today();

        return StockContainer::query()
            ->open()
            ->with(['item:id,name', 'lot:id,status', 'delivery:id,supplier_id', 'delivery.supplier:id,shortname'])
            ->select('stock_containers.*')
            ->addSelect(['remaining_quantity' => StockQuery::remainingSubquery('stock_containers.id')])
            ->get()
            ->map(fn (StockContainer $container): array => [
                'key' => "c{$container->id}",
                'id' => $container->id,
                'item_id' => $container->item_id,
                'item' => $container->item?->name ?? 'Gebinde',
                'specification' => $container->specification,
                'charge' => (string) $container->charge,
                'supplier_id' => $container->delivery?->supplier_id,
                'supplier' => $container->delivery?->supplier?->shortname,
                'bestbefore' => $container->bestbefore?->format('d.m.Y'),
                'expired' => $container->bestbefore !== null && CarbonImmutable::parse($container->bestbefore)->lt($today),
                'lot_status' => $container->lot?->status,
                'expected' => round((float) $container->remaining_quantity, 3),
            ])
            ->sortBy([['item', 'asc'], ['charge', 'asc'], ['id', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Every packaging item with its pooled warehouse stock.
     *
     * @return list<array{key: string, id: int, item: string, specification: ?string, expected: float}>
     */
    #[Computed]
    public function packagingRows(): array
    {
        $items = Item::query()->packaging()->where('is_container_tracked', false)->orderBy('name')->get(['id', 'name', 'full_name']);
        $stock = app(StockQuery::class)->quantityByItem(LocationCode::Warehouse, $items->modelKeys());

        return $items->map(fn (Item $item): array => [
            'key' => "p{$item->id}",
            'id' => $item->id,
            'item' => $item->displayName(),
            'specification' => $item->full_name !== $item->name ? $item->full_name : null,
            'expected' => round($stock->get($item->id, 0.0), 3),
        ])->all();
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('book')
                ->label('Inventur buchen')
                ->icon('heroicon-o-check-badge')
                ->requiresConfirmation()
                ->modalIcon('heroicon-o-clipboard-document-check')
                ->modalHeading('Inventur buchen?')
                ->modalDescription(fn (): string => $this->confirmationText())
                ->modalSubmitActionLabel('Jetzt buchen')
                ->schema([
                    TextInput::make('note')
                        ->label('Notiz')
                        ->default(fn (): string => $this->defaultNote())
                        ->maxLength(255),
                ])
                ->action(fn (array $data) => $this->book($data['note'] ?? null)),
        ];
    }

    /**
     * Book every counted deviation in one transaction.
     */
    public function book(?string $note = null): void
    {
        try {
            [$containers, $pooled] = $this->countedPositions();
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Ungültige Eingabe')->body($e->getMessage())->send();

            return;
        }

        $plan = $this->plannedChanges($containers, $pooled);

        if ($plan['containers'] === [] && $plan['pooled'] === []) {
            Notification::make()->warning()->title('Keine Abweichungen')->body('Alle gezählten Bestände stimmen bereits.')->send();

            return;
        }

        try {
            $lines = app(PostStocktake::class)->execute(
                $plan['containers'],
                $plan['pooled'],
                StockMovementReason::Stocktake,
                actor: auth()->user() instanceof User ? auth()->user() : null,
                actorSource: ActorSource::Ui,
                note: filled($note) ? trim($note) : $this->defaultNote(),
            );
        } catch (DomainException $e) {
            Notification::make()->danger()->title('Inventur nicht gebucht')->body($e->getMessage())->send();

            return;
        }

        $booked = collect($lines)->filter(fn (StocktakeLine $line): bool => $line->changed());
        $closed = $booked->filter(fn (StocktakeLine $line): bool => $line->closed)->count();

        unset($this->containerRows, $this->packagingRows);
        $this->clearCounts();

        Notification::make()
            ->success()
            ->title('Inventur gebucht')
            ->body($booked->count().' '.($booked->count() === 1 ? 'Position' : 'Positionen').' angepasst'.($closed > 0 ? ", davon {$closed} geschlossen" : '').'.')
            ->send();
    }

    public function defaultNote(): string
    {
        return 'Inventur '.now()->format('d.m.Y');
    }

    /**
     * "3 Anpassungen · Gebinde −45 g · Verpackung +12 Stk."
     */
    protected function confirmationText(): string
    {
        try {
            [$containers, $pooled] = $this->countedPositions();
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        $plan = $this->plannedChanges($containers, $pooled);
        $count = count($plan['containers']) + count($plan['pooled']);
        $parts = [$count.' '.($count === 1 ? 'Anpassung' : 'Anpassungen')];

        if ($plan['containers'] !== []) {
            $parts[] = 'Gebinde '.$this->signed($plan['containerDelta'], 'g');
        }

        if ($plan['pooled'] !== []) {
            $parts[] = 'Verpackung '.$this->signed($plan['pooledDelta'], 'Stk.');
        }

        if ($plan['closing'] > 0) {
            $parts[] = $plan['closing'].' '.($plan['closing'] === 1 ? 'Gebinde wird' : 'Gebinde werden').' geschlossen';
        }

        return implode(' · ', $parts).'.';
    }

    /**
     * The non-empty counts, as thousandths per container id and item id.
     *
     * @return array{0: array<int, int>, 1: array<int, int>}
     *
     * @throws InvalidArgumentException when a count is not a non-negative number
     */
    protected function countedPositions(): array
    {
        $containers = [];
        $pooled = [];

        foreach ($this->counts as $key => $value) {
            if ($value === null || trim((string) $value) === '') {
                continue;
            }

            $counted = self::parseCount((string) $value);
            $id = (int) substr((string) $key, 1);

            if (str_starts_with((string) $key, 'c')) {
                $containers[$id] = $counted;
            } elseif (str_starts_with((string) $key, 'p')) {
                $pooled[$id] = $counted;
            }
        }

        return [$containers, $pooled];
    }

    /**
     * Only counts that differ from live stock (or close a container).
     *
     * @param  array<int, int>  $containers
     * @param  array<int, int>  $pooled
     * @return array{containers: array<int, string>, pooled: array<int, string>, containerDelta: int, pooledDelta: int, closing: int}
     */
    protected function plannedChanges(array $containers, array $pooled): array
    {
        $expectedContainers = collect($this->containerRows)->pluck('expected', 'id');
        $expectedPooled = collect($this->packagingRows)->pluck('expected', 'id');
        $plan = ['containers' => [], 'pooled' => [], 'containerDelta' => 0, 'pooledDelta' => 0, 'closing' => 0];

        foreach ($containers as $id => $counted) {
            if (! $expectedContainers->has($id)) {
                continue;
            }

            $expected = Thousandths::parse((float) $expectedContainers->get($id));

            if ($counted !== $expected || $counted === 0) {
                $plan['containers'][$id] = Thousandths::format($counted);
                $plan['containerDelta'] += $counted - $expected;
                $plan['closing'] += $counted === 0 ? 1 : 0;
            }
        }

        foreach ($pooled as $id => $counted) {
            $expected = Thousandths::parse((float) $expectedPooled->get($id, 0.0));

            if ($expectedPooled->has($id) && $counted !== $expected) {
                $plan['pooled'][$id] = Thousandths::format($counted);
                $plan['pooledDelta'] += $counted - $expected;
            }
        }

        return $plan;
    }

    /**
     * Accept "1250", "1250,5", "1.250,5" and "1250.5".
     *
     * @throws InvalidArgumentException
     */
    public static function parseCount(string $value): int
    {
        $normalized = str_replace(' ', '', trim($value));

        if (str_contains($normalized, ',')) {
            $normalized = str_replace(['.', ','], ['', '.'], $normalized);
        }

        if (! preg_match('/^\d+(\.\d+)?$/', $normalized)) {
            throw new InvalidArgumentException("„{$value}“ ist keine gültige Menge.");
        }

        return Thousandths::parse($normalized);
    }

    protected function signed(int $thousandths, string $unit): string
    {
        $value = number_format(abs($thousandths) / Thousandths::SCALE, $unit === 'g' ? 1 : 0, ',', '.');
        $value = preg_replace('/,0$/', '', $value);

        return ($thousandths > 0 ? '+' : ($thousandths < 0 ? '−' : '±')).$value.' '.$unit;
    }

    /**
     * Forget every entered count and start the counting UI fresh.
     */
    public function clearCounts(): void
    {
        $this->resetCounts();
        $this->generation++;
    }

    protected function resetCounts(): void
    {
        $this->counts = collect($this->containerRows)->pluck('key')
            ->merge(collect($this->packagingRows)->pluck('key'))
            ->mapWithKeys(fn (string $key): array => [$key => ''])
            ->all();
    }

    /**
     * @return Collection<int, array{id: int|null, name: string}>
     */
    public function supplierOptions(): Collection
    {
        return collect($this->containerRows)
            ->filter(fn (array $row): bool => $row['supplier_id'] !== null)
            ->unique('supplier_id')
            ->map(fn (array $row): array => ['id' => $row['supplier_id'], 'name' => (string) $row['supplier']])
            ->sortBy('name')
            ->values();
    }

    /**
     * @return Collection<int, array{id: int, name: string}>
     */
    public function materialOptions(): Collection
    {
        return collect($this->containerRows)
            ->unique('item_id')
            ->map(fn (array $row): array => ['id' => $row['item_id'], 'name' => $row['item']])
            ->sortBy('name')
            ->values();
    }
}

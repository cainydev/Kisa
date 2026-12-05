<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Models\Item;
use App\Domain\Reporting\DTOs\MassBalanceRow;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Domain\Stock\Support\Thousandths;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Mengenflussrechnung / Warenstrombilanz straight from the ledger, per
 * material over a period [from, to] (whole days, both optional).
 *
 * Raw materials only: the organic mass balance is kept in kilograms, so
 * piece-counted packaging never mixes into its totals.
 *
 * Only entries at internal locations (warehouse, quarantine) count, so moving
 * stock between them nets out. A reversal counts as the type of the document
 * it reverses, so a cancelled production batch lowers the consumption of the
 * period it is booked in. Everything is one grouped query.
 */
class MassBalanceReport
{
    private ?CarbonImmutable $from;

    private ?CarbonImmutable $to;

    public function __construct(CarbonImmutable|string|null $from = null, CarbonImmutable|string|null $to = null)
    {
        $this->from = $from === null || $from === '' ? null : CarbonImmutable::parse($from)->startOfDay();
        $this->to = $to === null || $to === '' ? null : CarbonImmutable::parse($to)->startOfDay()->addDay();
    }

    public static function between(CarbonImmutable|string|null $from, CarbonImmutable|string|null $to): self
    {
        return new self($from, $to);
    }

    /**
     * One row per material with any stock or movement up to the end of the
     * period, ordered by receipts, largest first.
     *
     * @return Collection<int, MassBalanceRow>
     */
    public function rows(): Collection
    {
        $sums = $this->sums();
        $names = Item::namesFor($sums->keys());

        return $sums
            ->map(fn (array $sum, int $itemId): MassBalanceRow => new MassBalanceRow(
                itemId: $itemId,
                name: $names->get($itemId) ?? "#{$itemId}",
                opening: $sum['opening'],
                receipts: $sum['receipts'],
                consumption: $sum['consumption'],
                losses: $sum['losses'],
                adjustments: $sum['adjustments'],
                closing: round($sum['opening'] + $sum['receipts'] - $sum['consumption'] - $sum['losses'] + $sum['adjustments'], 3),
            ))
            ->filter(fn (MassBalanceRow $row): bool => $row->opening != 0.0 || $row->receipts != 0.0 || $row->consumption != 0.0
                || $row->losses != 0.0 || $row->adjustments != 0.0 || $row->closing != 0.0)
            ->sortBy([['receipts', 'desc'], ['name', 'asc']])
            ->values();
    }

    /**
     * @return array{items: int, opening: float, receipts: float, consumption: float, losses: float, adjustments: float, closing: float, implausible: int}
     */
    public function totals(): array
    {
        return self::totalsFor($this->rows());
    }

    /**
     * @param  Collection<int, MassBalanceRow>  $rows
     * @return array{items: int, opening: float, receipts: float, consumption: float, losses: float, adjustments: float, closing: float, implausible: int}
     */
    public static function totalsFor(Collection $rows): array
    {
        return [
            'items' => $rows->count(),
            'opening' => round($rows->sum('opening'), 3),
            'receipts' => round($rows->sum('receipts'), 3),
            'consumption' => round($rows->sum('consumption'), 3),
            'losses' => round($rows->sum('losses'), 3),
            'adjustments' => round($rows->sum('adjustments'), 3),
            'closing' => round($rows->sum('closing'), 3),
            'implausible' => $rows->reject(fn (MassBalanceRow $row): bool => $row->plausible())->count(),
        ];
    }

    /**
     * Signed internal-location sums per item and bucket, converted to
     * outflow-positive figures for consumption and losses.
     *
     * @return Collection<int, array{opening: float, receipts: float, consumption: float, losses: float, adjustments: float}>
     */
    private function sums(): Collection
    {
        $effectiveType = 'CASE WHEN documents.type = ? THEN reversed.type ELSE documents.type END';
        $inPeriod = $this->from === null ? '1 = 1' : 'stock_ledger_entries.occurred_at >= ?';
        $bindings = fn (string $type): array => array_values(array_filter([
            StockDocumentType::Reversal->value,
            $type,
            $this->from?->toDateTimeString(),
        ], fn ($binding): bool => $binding !== null));

        $bucket = fn (string $alias): string => "SUM(CASE WHEN {$effectiveType} = ? AND {$inPeriod} THEN stock_ledger_entries.quantity ELSE 0 END) as {$alias}";

        $query = StockLedgerEntry::query()
            ->join('stock_documents as documents', 'documents.id', '=', 'stock_ledger_entries.stock_document_id')
            ->leftJoin('stock_documents as reversed', 'reversed.id', '=', 'documents.reverses_document_id')
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_ledger_entries.location_id')
            ->join('items', 'items.id', '=', 'stock_ledger_entries.item_id')
            ->where('stock_locations.type', LocationType::Internal->value)
            ->where('items.type', ItemType::RawMaterial->value)
            ->when($this->to !== null, fn ($query) => $query->where('stock_ledger_entries.occurred_at', '<', $this->to->toDateTimeString()))
            ->groupBy('stock_ledger_entries.item_id')
            ->select('stock_ledger_entries.item_id')
            ->selectRaw($this->from === null
                ? '0 as opening'
                : 'SUM(CASE WHEN stock_ledger_entries.occurred_at < ? THEN stock_ledger_entries.quantity ELSE 0 END) as opening',
                $this->from === null ? [] : [$this->from->toDateTimeString()])
            ->selectRaw($bucket('receipts'), $bindings(StockDocumentType::Receipt->value))
            ->selectRaw($bucket('consumption'), $bindings(StockDocumentType::ProductionIssue->value))
            ->selectRaw($bucket('losses'), $bindings(StockDocumentType::Loss->value))
            ->selectRaw($bucket('adjustments'), $bindings(StockDocumentType::Adjustment->value));

        return $query->toBase()->get()->mapWithKeys(fn (object $row): array => [(int) $row->item_id => [
            'opening' => $this->grams($row->opening),
            'receipts' => $this->grams($row->receipts),
            'consumption' => -$this->grams($row->consumption),
            'losses' => -$this->grams($row->losses),
            'adjustments' => $this->grams($row->adjustments),
        ]]);
    }

    private function grams(int|float|string|null $quantity): float
    {
        return $quantity === null ? 0.0 : Thousandths::parse($quantity) / Thousandths::SCALE;
    }
}

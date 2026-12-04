<?php

namespace App\Domain\Stock\Services;

use App\Domain\Stock\DTOs\BackfillReport;
use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Bag;
use App\Models\BottlePosition;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Replays every legacy bag, discarded ones included, into the ledger: its
 * receipt, its draws in bottling order, and its waste. Where the legacy
 * numbers do not add up, the difference is booked explicitly with a reason
 * instead of letting a balance go negative:
 *
 *   Group A  discard_rounding      trashed exceeded what was physically left
 *   Group B  derived_amount_drift  the last draw(s) overdrew the bag
 *   Group C  unattributed_draw     the bag was overdrawn and still drawn later
 *            unrecorded_discard    soft-deleted with stock but no trashed
 *
 * Runs once (it is a no-op when migration documents exist) and finishes by
 * reconciling the whole ledger; any discrepancy rolls everything back.
 */
class BackfillHistoricalLedger
{
    /** @var array<string, int> */
    private array $counts = [];

    private int $adjustmentThousandths = 0;

    /** @var array<string, StockLocation> */
    private array $locations = [];

    public function __construct(private InventoryLedger $ledger) {}

    public function run(): BackfillReport
    {
        if (StockDocument::where('actor_source', ActorSource::Migration->value)->exists()) {
            return new BackfillReport(alreadyBackfilled: true);
        }

        $this->counts = array_fill_keys([
            'bags', 'receipts', 'consumptions', 'discards', 'discardRoundings',
            'derivedAmountDrifts', 'unattributedDraws', 'negativeTrashed', 'unrecordedDiscards',
        ], 0);
        $this->adjustmentThousandths = 0;
        $this->locations = [];

        foreach (LocationCode::cases() as $code) {
            $this->locations[$code->value] = StockLocation::byCode($code);
        }

        return DB::transaction(function (): BackfillReport {
            $draws = $this->drawsPerBag();

            Bag::withTrashed()
                ->with(['herb', 'delivery', 'lot'])
                ->orderBy('id')
                ->lazyById(200)
                ->each(fn (Bag $bag) => $this->replay($bag, $draws->get($bag->id, collect())));

            $problems = $this->ledger->reconcile();

            if ($problems !== []) {
                throw new RuntimeException("Historical ledger backfill does not reconcile:\n".implode("\n", $problems));
            }

            return new BackfillReport(
                bagsProcessed: $this->counts['bags'],
                receiptsPosted: $this->counts['receipts'],
                consumptionsPosted: $this->counts['consumptions'],
                discardsPosted: $this->counts['discards'],
                discardRoundings: $this->counts['discardRoundings'],
                derivedAmountDrifts: $this->counts['derivedAmountDrifts'],
                unattributedDraws: $this->counts['unattributedDraws'],
                negativeTrashedSkipped: $this->counts['negativeTrashed'],
                unrecordedDiscardsClosed: $this->counts['unrecordedDiscards'],
                adjustmentGrams: Thousandths::format($this->adjustmentThousandths),
            );
        });
    }

    /**
     * Every positive draw, grouped by bag, in bottling order.
     *
     * @return Collection<int, Collection<int, object>>
     */
    private function drawsPerBag(): Collection
    {
        return DB::table('ingredients')
            ->join('bottle_positions', 'bottle_positions.id', '=', 'ingredients.bottle_position_id')
            ->join('bottles', 'bottles.id', '=', 'bottle_positions.bottle_id')
            ->select('ingredients.id', 'ingredients.bag_id', 'ingredients.amount', 'ingredients.bottle_position_id', 'bottles.date')
            ->orderBy('bottles.date')
            ->orderBy('ingredients.id')
            ->get()
            ->map(function (object $draw): object {
                $draw->thousandths = Thousandths::parse($draw->amount ?? 0);
                $draw->date = CarbonImmutable::parse($draw->date)->startOfDay();

                return $draw;
            })
            ->filter(fn (object $draw): bool => $draw->thousandths > 0)
            ->groupBy('bag_id');
    }

    /**
     * @param  Collection<int, object>  $draws
     */
    private function replay(Bag $bag, Collection $draws): void
    {
        $this->counts['bags']++;

        $home = $draws->isEmpty() && $bag->lot->status === LotStatus::QualityInspection
            ? $this->location(LocationCode::Quarantine)
            : $this->location(LocationCode::Warehouse);

        $running = Thousandths::parse((int) $bag->size);

        if ($running > 0) {
            $this->move($bag, StockDocumentType::Receipt, $running, LocationCode::Supplier, $home,
                occurredAt: $bag->delivery?->delivered_date ?? $bag->created_at ?? now(),
                referenceType: $bag->delivery?->getMorphClass() ?? $bag->getMorphClass(),
                referenceId: $bag->delivery?->id ?? $bag->id,
            );
            $this->counts['receipts']++;
        } else {
            $running = 0;
        }

        foreach ($draws->values() as $index => $draw) {
            if ($running < $draw->thousandths) {
                $deficit = $draw->thousandths - $running;
                $drawnAgainLater = $draws->slice($index + 1)->contains(fn (object $later): bool => $later->date->gt($draw->date));
                $reason = $drawnAgainLater ? StockMovementReason::UnattributedDraw : StockMovementReason::DerivedAmountDrift;

                $this->move($bag, StockDocumentType::Adjustment, $deficit, LocationCode::Adjustment, $home,
                    occurredAt: $draw->date,
                    reason: $reason,
                    note: "Historical backfill: bag #{$bag->id} overdrawn",
                );
                $this->counts[$drawnAgainLater ? 'unattributedDraws' : 'derivedAmountDrifts']++;
                $this->adjustmentThousandths += $deficit;
                $running = $draw->thousandths;
            }

            $this->move($bag, StockDocumentType::ProductionIssue, $draw->thousandths, $home, LocationCode::Production,
                occurredAt: $draw->date,
                referenceType: (new BottlePosition)->getMorphClass(),
                referenceId: $draw->bottle_position_id,
            );
            $this->counts['consumptions']++;
            $running -= $draw->thousandths;
        }

        $trashed = (int) $bag->trashed;
        $lossDate = $bag->deleted_at ?? $bag->updated_at ?? now();

        if ($trashed < 0) {
            $this->counts['negativeTrashed']++;
        }

        if ($trashed > 0 && $running > 0) {
            $trashedThousandths = Thousandths::parse($trashed);
            $loss = min($running, $trashedThousandths);
            $clamped = $trashedThousandths > $running;

            $this->move($bag, StockDocumentType::Loss, $loss, $home, LocationCode::Scrap,
                occurredAt: $lossDate,
                reason: $clamped ? StockMovementReason::DiscardRounding : StockMovementReason::Discard,
                note: $clamped
                    ? "Historical backfill: bag #{$bag->id} legacy trashed {$trashed} g exceeded the remaining ".Thousandths::format($running).' g'
                    : null,
            );
            $this->counts[$clamped ? 'discardRoundings' : 'discards']++;
            $running -= $loss;
        }

        if ($bag->trashed() && $running > 0) {
            $this->move($bag, StockDocumentType::Loss, $running, $home, LocationCode::Scrap,
                occurredAt: $bag->deleted_at,
                reason: StockMovementReason::UnrecordedDiscard,
                note: "Historical backfill: bag #{$bag->id} soft-deleted without trashed",
            );
            $this->counts['unrecordedDiscards']++;
        }
    }

    private function move(
        Bag $bag,
        StockDocumentType $type,
        int $thousandths,
        LocationCode|StockLocation $from,
        LocationCode|StockLocation $to,
        CarbonInterface $occurredAt,
        ?StockMovementReason $reason = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $note = null,
    ): void {
        $this->ledger->post(new StockDocumentDraft(
            type: $type,
            occurredAt: $occurredAt,
            lines: [new StockTransferLine(
                itemId: $bag->herb->item_id,
                quantity: Thousandths::format($thousandths),
                fromLocationId: $this->location($from)->id,
                toLocationId: $this->location($to)->id,
                lotId: $bag->lot_id,
                bagId: $bag->id,
            )],
            reason: $reason,
            actorSource: ActorSource::Migration,
            referenceType: $referenceType ?? $bag->getMorphClass(),
            referenceId: $referenceId ?? $bag->id,
            note: $note,
        ));
    }

    private function location(LocationCode|StockLocation $location): StockLocation
    {
        return $location instanceof StockLocation ? $location : $this->locations[$location->value];
    }
}

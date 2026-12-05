<?php

use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Replays every historical container, closed ones included, into the
 * ledger: its receipt, its draws in production order, and its waste. Where
 * the legacy numbers do not add up, the difference is booked explicitly with
 * a reason instead of letting a balance go negative:
 *
 *   Group A  discard_rounding      written-off grams exceeded what was left
 *   Group B  derived_amount_drift  the last draw(s) overdrew the container
 *   Group C  unattributed_draw     overdrawn and still drawn later
 *            unrecorded_discard    closed with stock but nothing written off
 *
 * Reads the legacy quantity columns and draw rows through the query builder
 * (they are retired later), runs once (a no-op when migration documents
 * exist) and finishes by reconciling the whole ledger; any discrepancy rolls
 * everything back.
 */
return new class extends Migration
{
    /** Historical draws referenced the legacy position rows; the retirement migration relinks them to batches. */
    public const LEGACY_POSITION_MORPH = 'App\\Models\\BottlePosition';

    private const DELIVERY_MORPH = 'App\\Models\\Delivery';

    private const CONTAINER_MORPH = 'App\\Domain\\Stock\\Models\\StockContainer';

    /** @var array<string, int> */
    private array $counts = [];

    private int $adjustmentThousandths = 0;

    /** @var array<string, StockLocation> */
    private array $locations = [];

    public function up(): void
    {
        if (DB::table('stock_documents')->where('actor_source', ActorSource::Migration->value)->exists()) {
            return;
        }

        $this->counts = array_fill_keys([
            'containers', 'receipts', 'consumptions', 'discards', 'discardRoundings',
            'derivedAmountDrifts', 'unattributedDraws', 'negativeTrashed', 'unrecordedDiscards',
        ], 0);
        $this->adjustmentThousandths = 0;

        foreach (LocationCode::cases() as $code) {
            $this->locations[$code->value] = StockLocation::byCode($code);
        }

        DB::transaction(function (): void {
            $draws = $this->drawsPerContainer();

            DB::table('stock_containers')
                ->join('lots', 'lots.id', '=', 'stock_containers.lot_id')
                ->leftJoin('deliveries', 'deliveries.id', '=', 'stock_containers.delivery_id')
                ->select([
                    'stock_containers.id', 'stock_containers.item_id', 'stock_containers.lot_id', 'stock_containers.delivery_id',
                    'stock_containers.size', 'stock_containers.trashed', 'stock_containers.deleted_at',
                    'stock_containers.created_at', 'stock_containers.updated_at',
                    'lots.status as lot_status', 'deliveries.delivered_date',
                ])
                ->orderBy('stock_containers.id')
                ->lazyById(200, 'stock_containers.id', 'id')
                ->each(fn (object $container) => $this->replay($container, $draws->get($container->id, collect())));

            $problems = app(InventoryLedger::class)->reconcile();

            if ($problems !== []) {
                throw new RuntimeException("Historical ledger backfill does not reconcile:\n".implode("\n", $problems));
            }
        });

        Log::info('Historical stock ledger backfill finished.', [
            ...$this->counts,
            'adjustmentGrams' => Thousandths::format($this->adjustmentThousandths),
        ]);
    }

    /**
     * Remove the migration's documents through the query builder (the models
     * refuse deletes), then rebuild the balances from whatever entries remain.
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            $documents = DB::table('stock_documents')->where('actor_source', 'migration')->pluck('id');

            foreach ($documents->chunk(500) as $chunk) {
                DB::table('stock_ledger_entries')->whereIn('stock_document_id', $chunk->all())->delete();
            }

            foreach ($documents->chunk(500) as $chunk) {
                DB::table('stock_documents')->whereIn('id', $chunk->all())->delete();
            }

            DB::table('stock_balances')->delete();

            $now = now();
            DB::table('stock_ledger_entries')
                ->join('stock_locations', 'stock_locations.id', '=', 'stock_ledger_entries.location_id')
                ->where('stock_locations.type', 'internal')
                ->groupBy('location_id', 'item_id', 'lot_id', 'container_id')
                ->select('location_id', 'item_id', 'lot_id', 'container_id')
                ->selectRaw('SUM(quantity) as total')
                ->get()
                ->each(fn (object $row) => DB::table('stock_balances')->insert([
                    'balance_key' => "{$row->location_id}:{$row->item_id}:".($row->lot_id ?? 0).':'.($row->container_id ?? 0),
                    'location_id' => $row->location_id,
                    'item_id' => $row->item_id,
                    'lot_id' => $row->lot_id,
                    'container_id' => $row->container_id,
                    'quantity_on_hand' => Thousandths::format(Thousandths::parse($row->total ?? 0)),
                    'updated_at' => $now,
                ]));

            if (! DB::table('stock_documents')->exists()) {
                DB::table('number_sequences')->where('key', 'like', 'stock_doc:%')->delete();
            }
        });
    }

    /**
     * Every positive draw, grouped by container, in production order.
     *
     * @return Collection<int, Collection<int, object>>
     */
    private function drawsPerContainer(): Collection
    {
        return DB::table('ingredients')
            ->join('bottle_positions', 'bottle_positions.id', '=', 'ingredients.bottle_position_id')
            ->join('bottles', 'bottles.id', '=', 'bottle_positions.bottle_id')
            ->select('ingredients.id', 'ingredients.bag_id as container_id', 'ingredients.amount', 'ingredients.bottle_position_id', 'bottles.date')
            ->orderBy('bottles.date')
            ->orderBy('ingredients.id')
            ->get()
            ->map(function (object $draw): object {
                $draw->thousandths = Thousandths::parse($draw->amount ?? 0);
                $draw->date = CarbonImmutable::parse($draw->date)->startOfDay();

                return $draw;
            })
            ->filter(fn (object $draw): bool => $draw->thousandths > 0)
            ->groupBy('container_id');
    }

    /**
     * @param  Collection<int, object>  $draws
     */
    private function replay(object $container, Collection $draws): void
    {
        $this->counts['containers']++;

        $home = $draws->isEmpty() && $container->lot_status === 'quality_inspection'
            ? $this->locations[LocationCode::Quarantine->value]
            : $this->locations[LocationCode::Warehouse->value];

        $running = Thousandths::parse((int) $container->size);

        if ($running > 0) {
            $this->move($container, StockDocumentType::Receipt, $running, LocationCode::Supplier, $home,
                occurredAt: CarbonImmutable::parse($container->delivered_date ?? $container->created_at ?? now()),
                referenceType: $container->delivery_id !== null ? self::DELIVERY_MORPH : self::CONTAINER_MORPH,
                referenceId: $container->delivery_id ?? $container->id,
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

                $this->move($container, StockDocumentType::Adjustment, $deficit, LocationCode::Adjustment, $home,
                    occurredAt: $draw->date,
                    reason: $reason,
                    note: "Historical backfill: container #{$container->id} overdrawn",
                );
                $this->counts[$drawnAgainLater ? 'unattributedDraws' : 'derivedAmountDrifts']++;
                $this->adjustmentThousandths += $deficit;
                $running = $draw->thousandths;
            }

            $this->move($container, StockDocumentType::ProductionIssue, $draw->thousandths, $home, LocationCode::Production,
                occurredAt: $draw->date,
                referenceType: self::LEGACY_POSITION_MORPH,
                referenceId: $draw->bottle_position_id,
            );
            $this->counts['consumptions']++;
            $running -= $draw->thousandths;
        }

        $trashed = (int) $container->trashed;
        $lossDate = CarbonImmutable::parse($container->deleted_at ?? $container->updated_at ?? now());

        if ($trashed < 0) {
            $this->counts['negativeTrashed']++;
        }

        if ($trashed > 0 && $running > 0) {
            $trashedThousandths = Thousandths::parse($trashed);
            $loss = min($running, $trashedThousandths);
            $clamped = $trashedThousandths > $running;

            $this->move($container, StockDocumentType::Loss, $loss, $home, LocationCode::Scrap,
                occurredAt: $lossDate,
                reason: $clamped ? StockMovementReason::DiscardRounding : StockMovementReason::Discard,
                note: $clamped
                    ? "Historical backfill: container #{$container->id} legacy trashed {$trashed} g exceeded the remaining ".Thousandths::format($running).' g'
                    : null,
            );
            $this->counts[$clamped ? 'discardRoundings' : 'discards']++;
            $running -= $loss;
        }

        if ($container->deleted_at !== null && $running > 0) {
            $this->move($container, StockDocumentType::Loss, $running, $home, LocationCode::Scrap,
                occurredAt: CarbonImmutable::parse($container->deleted_at),
                reason: StockMovementReason::UnrecordedDiscard,
                note: "Historical backfill: container #{$container->id} closed without written-off grams",
            );
            $this->counts['unrecordedDiscards']++;
        }
    }

    private function move(
        object $container,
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
        $location = fn (LocationCode|StockLocation $location): StockLocation => $location instanceof StockLocation ? $location : $this->locations[$location->value];

        app(InventoryLedger::class)->post(new StockDocumentDraft(
            type: $type,
            occurredAt: $occurredAt,
            lines: [new StockTransferLine(
                itemId: (int) $container->item_id,
                quantity: Thousandths::format($thousandths),
                fromLocationId: $location($from)->id,
                toLocationId: $location($to)->id,
                lotId: (int) $container->lot_id,
                containerId: (int) $container->id,
            )],
            reason: $reason,
            actorSource: ActorSource::Migration,
            referenceType: $referenceType ?? self::CONTAINER_MORPH,
            referenceId: $referenceId ?? (int) $container->id,
            note: $note,
        ));
    }
};

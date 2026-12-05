<?php

namespace App\Domain\Stock\Services;

use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Models\Item;
use App\Domain\Shared\Services\SequenceGenerator;
use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Events\StockDocumentPosted;
use App\Domain\Stock\Exceptions\InsufficientStockException;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Support\Thousandths;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of stock. Every document is a balanced double entry: each
 * line moves a quantity out of one location and into another, so a
 * document's entries always sum to zero. Internal locations keep a
 * materialised, never-negative balance per item/lot/container.
 */
class InventoryLedger
{
    public function __construct(private SequenceGenerator $sequences) {}

    /**
     * @throws DomainException when the draft is invalid
     * @throws InsufficientStockException when an internal balance would go negative
     */
    public function post(StockDocumentDraft $draft): StockDocument
    {
        $document = DB::transaction(function () use ($draft): StockDocument {
            $lines = $this->validatedLines($draft);
            $deltas = $this->balanceDeltas($lines);
            $balances = $this->lockBalances($deltas);

            $this->assertSufficientStock($deltas, $balances);

            $year = $draft->occurredAt->format('Y');
            $now = now();

            $document = StockDocument::create([
                'document_number' => $this->sequences->nextFormatted("stock_doc:{$year}", "DOC-{$year}-", 6),
                'type' => $draft->type,
                'reason' => $draft->reason,
                'occurred_at' => $draft->occurredAt,
                'posted_at' => $now,
                'actor_id' => $draft->actor?->id,
                'actor_source' => $draft->actorSource,
                'reference_type' => $draft->referenceType,
                'reference_id' => $draft->referenceId,
                'reverses_document_id' => $draft->reversesDocumentId,
                'note' => $draft->note,
            ]);

            foreach ($lines as $line) {
                foreach ([[$line['from'], -$line['quantity']], [$line['to'], $line['quantity']]] as [$location, $quantity]) {
                    StockLedgerEntry::create([
                        'stock_document_id' => $document->id,
                        'location_id' => $location->id,
                        'item_id' => $line['item']->id,
                        'lot_id' => $line['lotId'],
                        'container_id' => $line['containerId'],
                        'quantity' => Thousandths::format($quantity),
                        'occurred_at' => $draft->occurredAt,
                        'created_at' => $now,
                    ]);
                }
            }

            foreach ($deltas as $key => $delta) {
                $balance = $balances->get($key);
                $balance->quantity_on_hand = Thousandths::format($this->onHand($balance) + $delta['delta']);
                $balance->updated_at = $now;
                $balance->save();
            }

            return $document->load('entries');
        });

        StockDocumentPosted::dispatch($document);

        return $document;
    }

    /**
     * Storno: post the exact mirror image of a document. Goes through the same
     * stock check, so stock that has moved on since cannot be reversed.
     *
     * @throws DomainException when the document is a reversal or already reversed
     * @throws InsufficientStockException when the reversed stock is no longer there
     */
    public function reverse(
        StockDocument $original,
        ?User $actor = null,
        ActorSource $actorSource = ActorSource::Ui,
        ?string $note = null,
        ?CarbonInterface $occurredAt = null,
    ): StockDocument {
        return DB::transaction(function () use ($original, $actor, $actorSource, $note, $occurredAt): StockDocument {
            $original = StockDocument::query()->whereKey($original->id)->with('entries')->lockForUpdate()->firstOrFail();

            if ($original->type === StockDocumentType::Reversal) {
                throw new DomainException("Document {$original->document_number} is a reversal and cannot itself be reversed.");
            }

            if (StockDocument::where('reverses_document_id', $original->id)->exists()) {
                throw new DomainException("Document {$original->document_number} has already been reversed.");
            }

            $lines = $original->entries
                ->sortBy('id')
                ->values()
                ->chunk(2)
                ->map(function (Collection $pair) use ($original): StockTransferLine {
                    if ($pair->count() !== 2) {
                        throw new DomainException("Document {$original->document_number} has unpaired entries and cannot be reversed.");
                    }

                    [$out, $in] = $pair->values()->all();

                    if (Thousandths::parse($out->getRawOriginal('quantity')) >= 0 || $out->item_id !== $in->item_id) {
                        throw new DomainException("Document {$original->document_number} has unpaired entries and cannot be reversed.");
                    }

                    return new StockTransferLine(
                        itemId: $in->item_id,
                        quantity: $in->getRawOriginal('quantity'),
                        fromLocationId: $in->location_id,
                        toLocationId: $out->location_id,
                        lotId: $in->lot_id,
                        containerId: $in->container_id,
                    );
                })
                ->values()
                ->all();

            return $this->post(new StockDocumentDraft(
                type: StockDocumentType::Reversal,
                occurredAt: $occurredAt ?? now(),
                lines: $lines,
                reason: StockMovementReason::Reversal,
                actor: $actor,
                actorSource: $actorSource,
                referenceType: $original->reference_type,
                referenceId: $original->reference_id,
                note: $note ?? "Storno von {$original->document_number}",
                reversesDocumentId: $original->id,
            ));
        });
    }

    /**
     * Check the ledger's global invariants: every document sums to zero, and
     * every internal balance equals the sum of its entries.
     *
     * @return list<string> discrepancies; empty when the ledger is consistent
     */
    public function reconcile(): array
    {
        $problems = [];

        $documentSums = DB::table('stock_ledger_entries')
            ->join('stock_documents', 'stock_documents.id', '=', 'stock_ledger_entries.stock_document_id')
            ->groupBy('stock_documents.id', 'stock_documents.document_number')
            ->select('stock_documents.document_number')
            ->selectRaw('SUM(stock_ledger_entries.quantity) as total')
            ->get();

        foreach ($documentSums as $sum) {
            $total = Thousandths::parse($sum->total ?? 0);

            if ($total !== 0) {
                $problems[] = "Document {$sum->document_number} does not balance: entries sum to ".Thousandths::format($total).'.';
            }
        }

        $ledger = DB::table('stock_ledger_entries')
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_ledger_entries.location_id')
            ->where('stock_locations.type', LocationType::Internal->value)
            ->groupBy('location_id', 'item_id', 'lot_id', 'container_id')
            ->select('location_id', 'item_id', 'lot_id', 'container_id')
            ->selectRaw('SUM(quantity) as total')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                StockBalance::makeKey($row->location_id, $row->item_id, $row->lot_id, $row->container_id) => Thousandths::parse($row->total ?? 0),
            ]);

        $balances = DB::table('stock_balances')
            ->pluck('quantity_on_hand', 'balance_key')
            ->map(fn (int|float|string $quantity): int => Thousandths::parse($quantity));

        foreach ($ledger->keys()->merge($balances->keys())->unique()->sort()->values() as $key) {
            $expected = $ledger->get($key, 0);

            if (! $balances->has($key)) {
                $problems[] = "Balance {$key} is missing; its ledger entries sum to ".Thousandths::format($expected).'.';

                continue;
            }

            if ($balances->get($key) !== $expected) {
                $problems[] = "Balance {$key} holds ".Thousandths::format($balances->get($key))
                    .' but its ledger entries sum to '.Thousandths::format($expected).'.';
            }
        }

        return $problems;
    }

    /**
     * Validate the draft and resolve each line's models.
     *
     * @return list<array{item: Item, from: StockLocation, to: StockLocation, lotId: ?int, containerId: ?int, quantity: int}>
     */
    private function validatedLines(StockDocumentDraft $draft): array
    {
        if ($draft->lines === []) {
            throw new DomainException('A stock document needs at least one line.');
        }

        if ($draft->type->requiresReason() && $draft->reason === null) {
            throw new DomainException("A {$draft->type->value} document needs a reason.");
        }

        $lines = collect($draft->lines);
        $locations = StockLocation::query()
            ->whereKey($lines->flatMap(fn (StockTransferLine $line): array => [$line->fromLocationId, $line->toLocationId])->unique())
            ->get()
            ->keyBy('id');
        $items = Item::query()->whereKey($lines->pluck('itemId')->unique())->get()->keyBy('id');
        $lots = Lot::query()->whereKey($lines->pluck('lotId')->filter()->unique())->get()->keyBy('id');
        $containers = StockContainer::query()->whereKey($lines->pluck('containerId')->filter()->unique())->get()->keyBy('id');

        return $lines->map(function (StockTransferLine $line, int $index) use ($draft, $locations, $items, $lots, $containers): array {
            $number = $index + 1;
            $quantity = Thousandths::parse($line->quantity);

            if ($quantity <= 0) {
                throw new DomainException("Line {$number}: the quantity must be positive, got {$line->quantity}.");
            }

            if ($line->fromLocationId === $line->toLocationId) {
                throw new DomainException("Line {$number}: stock cannot move from a location to itself.");
            }

            $from = $locations->get($line->fromLocationId);
            $to = $locations->get($line->toLocationId);

            if ($from === null || $to === null) {
                throw new DomainException("Line {$number}: unknown stock location.");
            }

            $item = $items->get($line->itemId);

            if ($item === null) {
                throw new DomainException("Line {$number}: item #{$line->itemId} does not exist.");
            }

            if ($item->stock_source !== StockSource::Ledger) {
                throw new DomainException("Line {$number}: item #{$item->id} is stocked externally and cannot be posted to the ledger.");
            }

            $lot = $line->lotId !== null ? $lots->get($line->lotId) : null;

            if ($line->lotId !== null && ($lot === null || $lot->item_id !== $item->id)) {
                throw new DomainException("Line {$number}: lot #{$line->lotId} is not a lot of item #{$item->id}.");
            }

            if ($item->is_lot_tracked && $lot === null) {
                throw new DomainException("Line {$number}: item #{$item->id} is lot-tracked and needs a lot.");
            }

            $container = $line->containerId !== null ? $containers->get($line->containerId) : null;

            if ($line->containerId !== null && ($container === null || $container->lot_id !== $line->lotId)) {
                throw new DomainException("Line {$number}: container #{$line->containerId} does not belong to lot #{$line->lotId}.");
            }

            if ($item->is_container_tracked && $container === null) {
                throw new DomainException("Line {$number}: item #{$item->id} is tracked per container and needs a container.");
            }

            $consumes = $draft->type === StockDocumentType::ProductionIssue
                || ($from->code === LocationCode::Warehouse && $to->code === LocationCode::Production);

            if ($consumes && $lot !== null && ! $lot->status->canConsume()) {
                throw new DomainException("Line {$number}: lot #{$lot->id} is {$lot->status->value} and cannot be consumed.");
            }

            return [
                'item' => $item,
                'from' => $from,
                'to' => $to,
                'lotId' => $line->lotId,
                'containerId' => $line->containerId,
                'quantity' => $quantity,
            ];
        })->all();
    }

    /**
     * Net change per internal balance, keyed and sorted by balance key so
     * every posting locks rows in the same order.
     *
     * @param  list<array{item: Item, from: StockLocation, to: StockLocation, lotId: ?int, containerId: ?int, quantity: int}>  $lines
     * @return array<string, array{location: StockLocation, itemId: int, lotId: ?int, containerId: ?int, delta: int}>
     */
    private function balanceDeltas(array $lines): array
    {
        $deltas = [];

        foreach ($lines as $line) {
            foreach ([[$line['from'], -$line['quantity']], [$line['to'], $line['quantity']]] as [$location, $quantity]) {
                if (! $location->isInternal()) {
                    continue;
                }

                $key = StockBalance::makeKey($location->id, $line['item']->id, $line['lotId'], $line['containerId']);
                $deltas[$key] ??= [
                    'location' => $location,
                    'itemId' => $line['item']->id,
                    'lotId' => $line['lotId'],
                    'containerId' => $line['containerId'],
                    'delta' => 0,
                ];
                $deltas[$key]['delta'] += $quantity;
            }
        }

        ksort($deltas, SORT_STRING);

        return $deltas;
    }

    /**
     * Make sure every affected balance row exists, then lock them all in key
     * order.
     *
     * @param  array<string, array{location: StockLocation, itemId: int, lotId: ?int, containerId: ?int, delta: int}>  $deltas
     * @return Collection<string, StockBalance>
     */
    private function lockBalances(array $deltas): Collection
    {
        if ($deltas === []) {
            return collect();
        }

        $now = now();

        DB::table('stock_balances')->insertOrIgnore(array_map(fn (string $key, array $delta): array => [
            'balance_key' => $key,
            'location_id' => $delta['location']->id,
            'item_id' => $delta['itemId'],
            'lot_id' => $delta['lotId'],
            'container_id' => $delta['containerId'],
            'quantity_on_hand' => '0.000',
            'updated_at' => $now,
        ], array_keys($deltas), $deltas));

        return StockBalance::query()
            ->whereIn('balance_key', array_keys($deltas))
            ->orderBy('balance_key')
            ->lockForUpdate()
            ->get()
            ->keyBy('balance_key');
    }

    /**
     * @param  array<string, array{location: StockLocation, itemId: int, lotId: ?int, containerId: ?int, delta: int}>  $deltas
     * @param  Collection<string, StockBalance>  $balances
     */
    private function assertSufficientStock(array $deltas, Collection $balances): void
    {
        foreach ($deltas as $key => $delta) {
            $onHand = $this->onHand($balances->get($key));

            if ($onHand + $delta['delta'] < 0) {
                throw new InsufficientStockException(
                    itemId: $delta['itemId'],
                    locationCode: $delta['location']->code->value,
                    lotId: $delta['lotId'],
                    containerId: $delta['containerId'],
                    available: Thousandths::format($onHand),
                    requested: Thousandths::format(-$delta['delta']),
                );
            }
        }
    }

    private function onHand(StockBalance $balance): int
    {
        return Thousandths::parse($balance->getRawOriginal('quantity_on_hand') ?? 0);
    }
}

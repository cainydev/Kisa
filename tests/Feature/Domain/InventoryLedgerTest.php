<?php

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Exceptions\InsufficientStockException;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-04 09:00:00');

    $this->ledger = app(InventoryLedger::class);
    $this->materialA = materialNamed('Material A');
    $this->containerA = containerOf($this->materialA, 1000, ['charge' => 'K-1']);
    $this->containerB = containerOf($this->materialA, 1000, ['charge' => 'K-1']);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function containerLine(StockContainer $bag, int|float|string $quantity, LocationCode $from, LocationCode $to, array $overrides = []): StockTransferLine
{
    return new StockTransferLine(...[
        'itemId' => $bag->item_id,
        'quantity' => $quantity,
        'fromLocationId' => locationId($from),
        'toLocationId' => locationId($to),
        'lotId' => $bag->lot_id,
        'containerId' => $bag->id,
        ...$overrides,
    ]);
}

/**
 * @param  list<StockTransferLine>  $lines
 */
function postStock(StockDocumentType $type, array $lines, ?StockMovementReason $reason = null): StockDocument
{
    return app(InventoryLedger::class)->post(new StockDocumentDraft(
        type: $type,
        occurredAt: now(),
        lines: $lines,
        reason: $reason,
    ));
}

function receiveContainer(StockContainer $bag, int|float|string $quantity, LocationCode $into = LocationCode::Warehouse): StockDocument
{
    return postStock(StockDocumentType::Receipt, [containerLine($bag, $quantity, LocationCode::Supplier, $into)]);
}

function documentSum(StockDocument $document): int
{
    return $document->entries->sum(fn (StockLedgerEntry $entry): int => Thousandths::parse($entry->getRawOriginal('quantity')));
}

describe('posting', function () {
    it('books a receipt as a balanced double entry', function () {
        $receipt = receiveContainer($this->containerA, 1000);

        expect($receipt->document_number)->toBe('DOC-2026-000001')
            ->and($receipt->type)->toBe(StockDocumentType::Receipt)
            ->and($receipt->actor_source)->toBe(ActorSource::Ui)
            ->and($receipt->entries)->toHaveCount(2)
            ->and($receipt->entries->pluck('quantity')->all())->toBe(['-1000.000', '1000.000'])
            ->and(documentSum($receipt))->toBe(0)
            ->and(containerOnHand($this->containerA))->toBe('1000.000')
            ->and(StockBalance::count())->toBe(1);
    });

    it('numbers documents per year of occurrence', function () {
        receiveContainer($this->containerA, 10);
        $older = $this->ledger->post(new StockDocumentDraft(
            type: StockDocumentType::Receipt,
            occurredAt: CarbonImmutable::parse('2024-05-01'),
            lines: [containerLine($this->containerB, 10, LocationCode::Supplier, LocationCode::Warehouse)],
        ));

        expect($older->document_number)->toBe('DOC-2024-000001');
    });

    it('moves stock through issue, loss, transfer and adjustment', function () {
        receiveContainer($this->containerA, 1000);

        $issue = postStock(StockDocumentType::ProductionIssue, [containerLine($this->containerA, 300, LocationCode::Warehouse, LocationCode::Production)]);
        $loss = postStock(StockDocumentType::Loss, [containerLine($this->containerA, 50, LocationCode::Warehouse, LocationCode::Scrap)], StockMovementReason::Spillage);
        $transfer = postStock(StockDocumentType::Transfer, [containerLine($this->containerA, 100, LocationCode::Warehouse, LocationCode::Quarantine)]);
        $adjustment = postStock(StockDocumentType::Adjustment, [containerLine($this->containerA, 5, LocationCode::Adjustment, LocationCode::Warehouse)], StockMovementReason::InventoryCount);

        expect(collect([$issue, $loss, $transfer, $adjustment])->map(fn (StockDocument $document): int => documentSum($document))->all())
            ->toBe([0, 0, 0, 0])
            ->and(containerOnHand($this->containerA))->toBe('555.000')
            ->and(containerOnHand($this->containerA, LocationCode::Quarantine))->toBe('100.000')
            ->and($loss->reason)->toBe(StockMovementReason::Spillage)
            ->and(StockBalance::count())->toBe(2);
    });

    it('adds fractions exactly', function () {
        receiveContainer($this->containerA, '0.100');
        receiveContainer($this->containerA, '0.200');

        expect(containerOnHand($this->containerA))->toBe('0.300');
    });

    it('never drifts on fractional grams', function () {
        receiveContainer($this->containerA, 1000);

        foreach (range(1, 7) as $draw) {
            postStock(StockDocumentType::ProductionIssue, [containerLine($this->containerA, '125.555', LocationCode::Warehouse, LocationCode::Production)]);
        }

        expect(containerOnHand($this->containerA))->toBe('121.115')
            ->and($this->ledger->reconcile())->toBe([]);
    });

    it('draws from two containers in one production issue', function () {
        receiveContainer($this->containerA, 30);
        receiveContainer($this->containerB, 1000);

        $issue = postStock(StockDocumentType::ProductionIssue, [
            containerLine($this->containerA, 30, LocationCode::Warehouse, LocationCode::Production),
            containerLine($this->containerB, 470, LocationCode::Warehouse, LocationCode::Production),
        ]);

        expect($issue->entries)->toHaveCount(4)
            ->and(documentSum($issue))->toBe(0)
            ->and(containerOnHand($this->containerA))->toBe('0.000')
            ->and(containerOnHand($this->containerB))->toBe('530.000');
    });

    it('records the actor, source, reference and note', function () {
        $document = $this->ledger->post(new StockDocumentDraft(
            type: StockDocumentType::Receipt,
            occurredAt: now(),
            lines: [containerLine($this->containerA, 10, LocationCode::Supplier, LocationCode::Warehouse)],
            actor: operatorUser(),
            actorSource: ActorSource::Mcp,
            referenceType: $this->containerA->getMorphClass(),
            referenceId: $this->containerA->id,
            note: 'Testeingang',
        ));

        expect($document->actor->is(operatorUser()))->toBeTrue()
            ->and($document->actor_source)->toBe(ActorSource::Mcp)
            ->and($document->reference->is($this->containerA))->toBeTrue()
            ->and($document->note)->toBe('Testeingang')
            ->and($this->containerA->ledgerEntries)->toHaveCount(2)
            ->and($this->containerA->lot->stockBalances)->toHaveCount(1);
    });

    it('keeps one balance row for an item without lot or container', function () {
        $cartons = Item::create([
            'name' => 'Cartons',
            'type' => ItemType::Packaging,
            'base_unit' => UnitOfMeasure::Piece,
            'stock_source' => StockSource::Ledger,
        ]);
        $line = fn (int $quantity, LocationCode $from, LocationCode $to): StockTransferLine => new StockTransferLine(
            $cartons->id, $quantity, locationId($from), locationId($to),
        );

        postStock(StockDocumentType::Receipt, [$line(500, LocationCode::Supplier, LocationCode::Warehouse)]);
        postStock(StockDocumentType::Receipt, [$line(200, LocationCode::Supplier, LocationCode::Warehouse)]);
        postStock(StockDocumentType::ProductionIssue, [$line(120, LocationCode::Warehouse, LocationCode::Production)]);

        $balances = StockBalance::where('item_id', $cartons->id)->get();

        expect($balances)->toHaveCount(1)
            ->and($balances->first()->balance_key)->toBe(locationId(LocationCode::Warehouse).":{$cartons->id}:0:0")
            ->and($balances->first()->lot_id)->toBeNull()
            ->and($balances->first()->container_id)->toBeNull()
            ->and($balances->first()->quantity_on_hand)->toBe('580.000');
    });
});

describe('stock check', function () {
    it('refuses to take a container below zero without writing anything', function () {
        receiveContainer($this->containerA, 100);
        receiveContainer($this->containerB, 1000);

        expect(fn () => postStock(StockDocumentType::ProductionIssue, [
            containerLine($this->containerB, 50, LocationCode::Warehouse, LocationCode::Production),
            containerLine($this->containerA, '100.001', LocationCode::Warehouse, LocationCode::Production),
        ]))->toThrow(InsufficientStockException::class, 'available 100.000, requested 100.001');

        expect(StockDocument::count())->toBe(2)
            ->and(containerOnHand($this->containerA))->toBe('100.000')
            ->and(containerOnHand($this->containerB))->toBe('1000.000');
    });

    it('carries the context of the shortfall', function () {
        try {
            postStock(StockDocumentType::ProductionIssue, [containerLine($this->containerA, 5, LocationCode::Warehouse, LocationCode::Production)]);
        } catch (InsufficientStockException $e) {
            expect($e->itemId)->toBe($this->materialA->id)
                ->and($e->locationCode)->toBe('warehouse')
                ->and($e->lotId)->toBe($this->containerA->lot_id)
                ->and($e->containerId)->toBe($this->containerA->id)
                ->and($e->available)->toBe('0.000')
                ->and($e->requested)->toBe('5.000');

            return;
        }

        $this->fail('Expected an InsufficientStockException.');
    });

    it('nets lines on the same container before checking', function () {
        receiveContainer($this->containerA, 10);

        postStock(StockDocumentType::Transfer, [
            containerLine($this->containerA, 10, LocationCode::Warehouse, LocationCode::Quarantine),
            containerLine($this->containerA, 10, LocationCode::Quarantine, LocationCode::Warehouse),
        ]);

        expect(containerOnHand($this->containerA))->toBe('10.000')
            ->and(containerOnHand($this->containerA, LocationCode::Quarantine))->toBe('0.000');
    });

    it('lets virtual locations go negative', function () {
        receiveContainer($this->containerA, 10);

        $supplier = StockLedgerEntry::where('location_id', locationId(LocationCode::Supplier))->sum('quantity');

        expect((float) $supplier)->toBe(-10.0)
            ->and(StockBalance::where('location_id', locationId(LocationCode::Supplier))->exists())->toBeFalse();
    });

    it('is enforced by the database itself', function () {
        receiveContainer($this->containerA, 10);

        expect(fn () => DB::table('stock_balances')->update(['quantity_on_hand' => '-0.001']))
            ->toThrow(QueryException::class, 'stock_balances_quantity_non_negative');
    });

    it('refuses a negative balance on insert too', function () {
        expect(fn () => DB::table('stock_balances')->insert([
            'balance_key' => 'x',
            'location_id' => locationId(LocationCode::Warehouse),
            'item_id' => $this->materialA->id,
            'quantity_on_hand' => '-1.000',
            'updated_at' => now(),
        ]))->toThrow(QueryException::class, 'stock_balances_quantity_non_negative');
    });
});

describe('validation', function () {
    it('rejects invalid drafts', function (Closure $draft, string $message) {
        receiveContainer($this->containerA, 100);

        expect(fn () => $this->ledger->post($draft()))->toThrow(DomainException::class, $message);

        expect(StockDocument::count())->toBe(1);
    })->with([
        'no lines' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), []),
            'at least one line',
        ],
        'loss without reason' => [
            fn () => new StockDocumentDraft(StockDocumentType::Loss, now(), [containerLine(test()->containerA, 1, LocationCode::Warehouse, LocationCode::Scrap)]),
            'loss document needs a reason',
        ],
        'adjustment without reason' => [
            fn () => new StockDocumentDraft(StockDocumentType::Adjustment, now(), [containerLine(test()->containerA, 1, LocationCode::Adjustment, LocationCode::Warehouse)]),
            'adjustment document needs a reason',
        ],
        'zero quantity' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, 0, LocationCode::Supplier, LocationCode::Warehouse)]),
            'must be positive',
        ],
        'negative quantity' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, -5, LocationCode::Supplier, LocationCode::Warehouse)]),
            'must be positive',
        ],
        'below a thousandth' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, '0.0004', LocationCode::Supplier, LocationCode::Warehouse)]),
            'must be positive',
        ],
        'same location' => [
            fn () => new StockDocumentDraft(StockDocumentType::Transfer, now(), [containerLine(test()->containerA, 1, LocationCode::Warehouse, LocationCode::Warehouse)]),
            'to itself',
        ],
        'unknown location' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, 1, LocationCode::Supplier, LocationCode::Warehouse, ['toLocationId' => 999])]),
            'unknown stock location',
        ],
        'unknown item' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, 1, LocationCode::Supplier, LocationCode::Warehouse, ['itemId' => 999999])]),
            'does not exist',
        ],
        'externally stocked variant' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [new StockTransferLine(
                productVariant('Product A', [test()->materialA->id => 100])->item_id, 1, locationId(LocationCode::Supplier), locationId(LocationCode::Warehouse),
            )]),
            'stocked externally',
        ],
        'missing lot' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, 1, LocationCode::Supplier, LocationCode::Warehouse, ['lotId' => null, 'containerId' => null])]),
            'needs a lot',
        ],
        'missing container' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, 1, LocationCode::Supplier, LocationCode::Warehouse, ['containerId' => null])]),
            'needs a container',
        ],
        'lot of another material' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, 1, LocationCode::Supplier, LocationCode::Warehouse, [
                'lotId' => containerOf(materialNamed('Material B'), 100, ['charge' => 'M-1'])->lot_id,
            ])]),
            'is not a lot of item',
        ],
        'container of another lot' => [
            fn () => new StockDocumentDraft(StockDocumentType::Receipt, now(), [containerLine(test()->containerA, 1, LocationCode::Supplier, LocationCode::Warehouse, [
                'containerId' => containerOf(test()->materialA, 100, ['charge' => 'K-2'])->id,
            ])]),
            'does not belong to lot',
        ],
    ]);
});

describe('quality gate', function () {
    it('refuses to consume a lot that is not released', function (LotStatus $status) {
        receiveContainer($this->containerA, 100);
        $this->containerA->lot->update(['status' => $status]);

        expect(fn () => postStock(StockDocumentType::ProductionIssue, [containerLine($this->containerA, 10, LocationCode::Warehouse, LocationCode::Production)]))
            ->toThrow(DomainException::class, "is {$status->value} and cannot be consumed")
            ->and(fn () => postStock(StockDocumentType::Transfer, [containerLine($this->containerA, 10, LocationCode::Warehouse, LocationCode::Production)]))
            ->toThrow(DomainException::class, 'cannot be consumed');
    })->with([LotStatus::QualityInspection, LotStatus::Blocked]);

    it('still lets a held lot be released or scrapped', function (LotStatus $status) {
        $this->containerA->lot->update(['status' => $status]);
        receiveContainer($this->containerA, 100, into: LocationCode::Quarantine);

        postStock(StockDocumentType::Transfer, [containerLine($this->containerA, 60, LocationCode::Quarantine, LocationCode::Warehouse)]);
        postStock(StockDocumentType::Loss, [containerLine($this->containerA, 40, LocationCode::Quarantine, LocationCode::Scrap)], StockMovementReason::Expired);

        expect(containerOnHand($this->containerA))->toBe('60.000')
            ->and(containerOnHand($this->containerA, LocationCode::Quarantine))->toBe('0.000');
    })->with([LotStatus::QualityInspection, LotStatus::Blocked]);
});

describe('reversal', function () {
    it('reverses a receipt', function () {
        $receipt = receiveContainer($this->containerA, 250);

        $reversal = $this->ledger->reverse($receipt, operatorUser(), note: 'Falsch gebucht');

        expect($reversal->type)->toBe(StockDocumentType::Reversal)
            ->and($reversal->reason)->toBe(StockMovementReason::Reversal)
            ->and($reversal->reverses_document_id)->toBe($receipt->id)
            ->and($reversal->note)->toBe('Falsch gebucht')
            ->and($reversal->entries->pluck('quantity')->all())->toBe(['-250.000', '250.000'])
            ->and($reversal->entries->first()->location_id)->toBe(locationId(LocationCode::Warehouse))
            ->and($receipt->fresh()->reversalDocument->is($reversal))->toBeTrue()
            ->and($reversal->reversedDocument->is($receipt))->toBeTrue()
            ->and(containerOnHand($this->containerA))->toBe('0.000');
    });

    it('reverses a production issue over two containers', function () {
        receiveContainer($this->containerA, 100);
        receiveContainer($this->containerB, 100);
        $issue = postStock(StockDocumentType::ProductionIssue, [
            containerLine($this->containerA, '30.5', LocationCode::Warehouse, LocationCode::Production),
            containerLine($this->containerB, 70, LocationCode::Warehouse, LocationCode::Production),
        ]);

        $this->ledger->reverse($issue);

        expect(containerOnHand($this->containerA))->toBe('100.000')
            ->and(containerOnHand($this->containerB))->toBe('100.000')
            ->and($this->ledger->reconcile())->toBe([]);
    });

    it('cannot reverse a document twice', function () {
        $receipt = receiveContainer($this->containerA, 10);
        $this->ledger->reverse($receipt);

        expect(fn () => $this->ledger->reverse($receipt))->toThrow(DomainException::class, 'already been reversed');
    });

    it('cannot reverse a reversal', function () {
        $reversal = $this->ledger->reverse(receiveContainer($this->containerA, 10));

        expect(fn () => $this->ledger->reverse($reversal))->toThrow(DomainException::class, 'is a reversal');
    });

    it('refuses to reverse a document with an odd number of entries', function () {
        $receipt = receiveContainer($this->containerA, 10);
        DB::table('stock_ledger_entries')->where('stock_document_id', $receipt->id)->where('quantity', '<', 0)->delete();

        expect(fn () => $this->ledger->reverse($receipt))->toThrow(DomainException::class, 'has unpaired entries');
    });

    it('cannot reverse a receipt whose stock was consumed', function () {
        $receipt = receiveContainer($this->containerA, 100);
        postStock(StockDocumentType::ProductionIssue, [containerLine($this->containerA, 40, LocationCode::Warehouse, LocationCode::Production)]);

        expect(fn () => $this->ledger->reverse($receipt))->toThrow(InsufficientStockException::class);
        expect($receipt->fresh()->reversalDocument)->toBeNull();
    });
});

describe('immutability', function () {
    beforeEach(function () {
        $this->receipt = receiveContainer($this->containerA, 10);
    });

    it('refuses to change or delete a document', function () {
        expect(fn () => $this->receipt->update(['note' => 'x']))->toThrow(LogicException::class, 'Stock documents are immutable.')
            ->and(fn () => $this->receipt->delete())->toThrow(LogicException::class, 'Stock documents are immutable.');
    });

    it('refuses to change or delete an entry', function () {
        $entry = $this->receipt->entries->first();

        expect(fn () => $entry->update(['quantity' => 1]))->toThrow(LogicException::class, 'Stock ledger entries are immutable.')
            ->and(fn () => $entry->delete())->toThrow(LogicException::class, 'Stock ledger entries are immutable.');
    });

    it('refuses to delete a balance or a location', function () {
        expect(fn () => StockBalance::first()->delete())->toThrow(LogicException::class, 'Stock balances cannot be deleted.')
            ->and(fn () => StockLocation::byCode(LocationCode::Scrap)->delete())->toThrow(LogicException::class, 'cannot be deleted');
    });
});

describe('locations', function () {
    it('seeds the six canonical locations', function () {
        expect(StockLocation::orderBy('id')->get()->map(fn (StockLocation $location): array => [
            $location->code->value, $location->name, $location->type->value, $location->allow_negative,
        ])->all())->toBe([
            ['warehouse', 'Lager', 'internal', false],
            ['quarantine', 'Quarantäne', 'internal', false],
            ['supplier', 'Lieferant', 'virtual', true],
            ['production', 'Produktion', 'virtual', true],
            ['scrap', 'Verlust / Ausschuss', 'virtual', true],
            ['adjustment', 'Bestandskorrektur', 'virtual', true],
        ]);
    });
});

describe('reconcile', function () {
    it('finds nothing on a consistent ledger', function () {
        receiveContainer($this->containerA, 100);
        postStock(StockDocumentType::ProductionIssue, [containerLine($this->containerA, '33.333', LocationCode::Warehouse, LocationCode::Production)]);

        expect($this->ledger->reconcile())->toBe([]);
    });

    it('detects a tampered balance', function () {
        receiveContainer($this->containerA, 100);
        DB::table('stock_balances')->update(['quantity_on_hand' => '90.000']);

        expect($this->ledger->reconcile())->toBe([
            'Balance '.StockBalance::first()->balance_key.' holds 90.000 but its ledger entries sum to 100.000.',
        ]);
    });

    it('detects a missing balance and an unbalanced document', function () {
        $receipt = receiveContainer($this->containerA, 100);
        $key = StockBalance::first()->balance_key;
        DB::table('stock_balances')->delete();
        DB::table('stock_ledger_entries')->where('quantity', '<', 0)->update(['quantity' => '-99.000']);

        expect($this->ledger->reconcile())->toBe([
            "Document {$receipt->document_number} does not balance: entries sum to 1.000.",
            "Balance {$key} is missing; its ledger entries sum to 100.000.",
        ]);
    });
});

describe('fixed-point quantities', function () {
    it('parses and formats exactly', function () {
        expect(Thousandths::parse('125.5'))->toBe(125500)
            ->and(Thousandths::parse(0.1) + Thousandths::parse(0.2))->toBe(Thousandths::parse('0.3'))
            ->and(Thousandths::parse(42))->toBe(42000)
            ->and(Thousandths::parse('-0.004'))->toBe(-4)
            ->and(Thousandths::parse('.5'))->toBe(500)
            ->and(Thousandths::parse('1.0005'))->toBe(1001)
            ->and(Thousandths::format(125500))->toBe('125.500')
            ->and(Thousandths::format(-4))->toBe('-0.004')
            ->and(Thousandths::format(0))->toBe('0.000');
    });

    it('rejects text that is not a number', function () {
        expect(fn () => Thousandths::parse('12,5'))->toThrow(InvalidArgumentException::class);
    });
});

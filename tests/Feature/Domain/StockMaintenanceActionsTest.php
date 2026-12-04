<?php

use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Actions\PostInventoryAdjustment;
use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\DTOs\ReceivedBagInput;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Exceptions\InsufficientStockException;
use App\Domain\Stock\Models\StockDocument;
use App\Models\Bag;
use App\Models\Supplier;
use Carbon\CarbonImmutable;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-04 09:00:00');

    $this->kamille = herbNamed('Kamille');
    $this->bag = receivedSack(approved: true);
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * A 1000 g sack received through ReceiveDelivery, released or held.
 */
function receivedSack(bool $approved, int $grams = 1000): Bag
{
    $delivery = app(ReceiveDelivery::class)->execute(
        supplierId: Supplier::factory()->create()->id,
        deliveredDate: CarbonImmutable::parse('2026-11-02'),
        bioInspection: ['approved' => $approved],
        bags: [new ReceivedBagInput(herbId: test()->kamille->id, charge: 'K-'.uniqid(), sizeGrams: $grams)],
        recipientUserId: operatorUser()->id,
    );

    return $delivery->bags->first();
}

function lossesOf(Bag $bag): int
{
    return StockDocument::where('type', StockDocumentType::Loss->value)->where('reference_id', $bag->id)->count();
}

describe('recording a loss', function () {
    it('books a dated loss from the warehouse and keeps the legacy waste in step', function () {
        $loss = app(RecordStockLoss::class)->execute(
            $this->bag,
            '125.5',
            StockMovementReason::Spillage,
            occurredAt: CarbonImmutable::parse('2026-12-01 14:30'),
            actor: operatorUser(),
            note: 'Beim Umfüllen verschüttet',
        );

        expect($loss->type)->toBe(StockDocumentType::Loss)
            ->and($loss->reason)->toBe(StockMovementReason::Spillage)
            ->and($loss->occurred_at->toDateTimeString())->toBe('2026-12-01 14:30:00')
            ->and($loss->reference->is($this->bag))->toBeTrue()
            ->and($loss->note)->toBe('Beim Umfüllen verschüttet')
            ->and($loss->entries->pluck('location_id')->all())->toBe([locationId(LocationCode::Warehouse), locationId(LocationCode::Scrap)])
            ->and(sackOnHand($this->bag))->toBe('874.500')
            ->and($this->bag->fresh()->trashed)->toBe(126)
            ->and($this->bag->fresh()->trashed())->toBeFalse();
    });

    it('takes a quarantined sack loss from quarantine', function () {
        $held = receivedSack(approved: false);

        app(RecordStockLoss::class)->execute($held, 20, StockMovementReason::Sample);

        expect(sackOnHand($held, LocationCode::Quarantine))->toBe('980.000');
    });

    it('rejects reasons that are not losses', function (StockMovementReason $reason) {
        expect(fn () => app(RecordStockLoss::class)->execute($this->bag, 10, $reason))
            ->toThrow(DomainException::class, 'kein Verlustgrund');
    })->with([StockMovementReason::InventoryCount, StockMovementReason::Reversal, StockMovementReason::UnrecordedDiscard]);

    it('only books from lager or quarantine', function () {
        expect(fn () => app(RecordStockLoss::class)->execute($this->bag, 10, StockMovementReason::Spillage, from: LocationCode::Production))
            ->toThrow(DomainException::class, 'Lager oder Quarantäne');
    });

    it('cannot lose more than the sack holds', function () {
        expect(fn () => app(RecordStockLoss::class)->execute($this->bag, '1000.001', StockMovementReason::Spillage))
            ->toThrow(InsufficientStockException::class);

        expect($this->bag->fresh()->trashed)->toBe(0)
            ->and(sackOnHand($this->bag))->toBe('1000.000');
    });
});

describe('closing an empty sack', function () {
    it('books the remainder as lost and closes the sack', function () {
        app(RecordStockLoss::class)->execute($this->bag, 100, StockMovementReason::Moisture);

        $loss = app(CloseEmptyContainer::class)->execute($this->bag, StockMovementReason::FillVariance, actor: operatorUser());

        $bag = Bag::withTrashed()->find($this->bag->id);
        expect($loss->reason)->toBe(StockMovementReason::FillVariance)
            ->and($loss->entries->pluck('quantity')->all())->toBe(['-900.000', '900.000'])
            ->and(sackOnHand($bag))->toBe('0.000')
            ->and($bag->trashed())->toBeTrue()
            ->and($bag->trashed)->toBe(1000);
    });

    it('drains a quarantined sack', function () {
        $held = receivedSack(approved: false);

        app(CloseEmptyContainer::class)->execute($held);

        expect(sackOnHand($held, LocationCode::Quarantine))->toBe('0.000')
            ->and(Bag::withTrashed()->find($held->id)->trashed())->toBeTrue();
    });

    it('does nothing for a sack that is already closed', function () {
        app(CloseEmptyContainer::class)->execute($this->bag);

        expect(app(CloseEmptyContainer::class)->execute($this->bag))->toBeNull()
            ->and(lossesOf($this->bag))->toBe(1);
    });

    it('closes a sack the ledger already shows as empty without a document', function () {
        app(RecordStockLoss::class)->execute($this->bag, 1000, StockMovementReason::Expired);

        expect(app(CloseEmptyContainer::class)->execute($this->bag))->toBeNull()
            ->and(Bag::withTrashed()->find($this->bag->id)->trashed())->toBeTrue()
            ->and(lossesOf($this->bag))->toBe(1);
    });

    it('closes a sack received before the ledger without posting', function () {
        $legacy = bagOf($this->kamille, 500);

        expect(app(CloseEmptyContainer::class)->execute($legacy))->toBeNull()
            ->and(Bag::withTrashed()->find($legacy->id)->trashed())->toBeTrue();
    });

    it('rejects reasons that cannot close a sack', function () {
        expect(fn () => app(CloseEmptyContainer::class)->execute($this->bag, StockMovementReason::InventoryCount))
            ->toThrow(DomainException::class, 'kein Grund');

        expect($this->bag->fresh()->trashed())->toBeFalse();
    });
});

describe('correcting stock', function () {
    it('books found surplus into the warehouse', function () {
        $adjustment = app(PostInventoryAdjustment::class)->execute($this->bag, 50, note: 'Inventur 2026');

        expect($adjustment->type)->toBe(StockDocumentType::Adjustment)
            ->and($adjustment->reason)->toBe(StockMovementReason::InventoryCount)
            ->and($adjustment->entries->pluck('location_id')->all())->toBe([locationId(LocationCode::Adjustment), locationId(LocationCode::Warehouse)])
            ->and(sackOnHand($this->bag))->toBe('1050.000');
    });

    it('books a shortage out of the warehouse', function () {
        app(PostInventoryAdjustment::class)->execute($this->bag, '-30.25', StockMovementReason::Moisture);

        expect(sackOnHand($this->bag))->toBe('969.750');
    });

    it('corrects quarantined stock', function () {
        $held = receivedSack(approved: false);

        app(PostInventoryAdjustment::class)->execute($held, -10, location: LocationCode::Quarantine);

        expect(sackOnHand($held, LocationCode::Quarantine))->toBe('990.000');
    });

    it('rejects a zero correction', function () {
        expect(fn () => app(PostInventoryAdjustment::class)->execute($this->bag, '0.0004'))
            ->toThrow(DomainException::class, 'ungleich null');
    });

    it('cannot correct below zero', function () {
        expect(fn () => app(PostInventoryAdjustment::class)->execute($this->bag, -1001))
            ->toThrow(InsufficientStockException::class);
    });

    it('only corrects lager or quarantine', function () {
        expect(fn () => app(PostInventoryAdjustment::class)->execute($this->bag, 5, location: LocationCode::Scrap))
            ->toThrow(DomainException::class, 'Lager oder Quarantäne');
    });
});

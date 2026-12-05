<?php

use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Actions\PostInventoryAdjustment;
use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Exceptions\InsufficientStockException;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Services\StockQuery;
use App\Models\Supplier;
use Carbon\CarbonImmutable;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-04 09:00:00');

    $this->materialA = materialNamed('Material A');
    $this->container = receivedContainer(approved: true);
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * A 1000 g container received through ReceiveDelivery, released or held.
 */
function receivedContainer(bool $approved, int $grams = 1000): StockContainer
{
    $delivery = app(ReceiveDelivery::class)->execute(
        supplierId: Supplier::factory()->create()->id,
        deliveredDate: CarbonImmutable::parse('2026-11-02'),
        bioInspection: ['approved' => $approved],
        containers: [new ReceivedContainerInput(itemId: test()->materialA->id, charge: 'K-'.uniqid(), quantity: $grams)],
        recipientUserId: operatorUser()->id,
    );

    return $delivery->containers->first();
}

/**
 * Grams booked as lost from the container, from the ledger.
 */
function trashedOf(StockContainer $container): float
{
    return app(StockQuery::class)->containerBreakdown([$container->id])->first()->trashed;
}

function lossesOf(StockContainer $container): int
{
    return StockDocument::where('type', StockDocumentType::Loss->value)->where('reference_id', $container->id)->count();
}

describe('recording a loss', function () {
    it('books a dated loss from the warehouse', function () {
        $loss = app(RecordStockLoss::class)->execute(
            $this->container,
            '125.5',
            StockMovementReason::Spillage,
            occurredAt: CarbonImmutable::parse('2026-12-01 14:30'),
            actor: operatorUser(),
            note: 'Beim Umfüllen verschüttet',
        );

        expect($loss->type)->toBe(StockDocumentType::Loss)
            ->and($loss->reason)->toBe(StockMovementReason::Spillage)
            ->and($loss->occurred_at->toDateTimeString())->toBe('2026-12-01 14:30:00')
            ->and($loss->reference->is($this->container))->toBeTrue()
            ->and($loss->note)->toBe('Beim Umfüllen verschüttet')
            ->and($loss->entries->pluck('location_id')->all())->toBe([locationId(LocationCode::Warehouse), locationId(LocationCode::Scrap)])
            ->and(containerOnHand($this->container))->toBe('874.500')
            ->and(trashedOf($this->container))->toBe(125.5)
            ->and($this->container->fresh()->isOpen())->toBeTrue();
    });

    it('takes a quarantined container loss from quarantine', function () {
        $held = receivedContainer(approved: false);

        app(RecordStockLoss::class)->execute($held, 20, StockMovementReason::Sample);

        expect(containerOnHand($held, LocationCode::Quarantine))->toBe('980.000');
    });

    it('rejects reasons that are not losses', function (StockMovementReason $reason) {
        expect(fn () => app(RecordStockLoss::class)->execute($this->container, 10, $reason))
            ->toThrow(DomainException::class, 'kein Verlustgrund');
    })->with([StockMovementReason::InventoryCount, StockMovementReason::Reversal, StockMovementReason::UnrecordedDiscard]);

    it('only books from lager or quarantine', function () {
        expect(fn () => app(RecordStockLoss::class)->execute($this->container, 10, StockMovementReason::Spillage, from: LocationCode::Production))
            ->toThrow(DomainException::class, 'Lager oder Quarantäne');
    });

    it('cannot lose more than the container holds', function () {
        expect(fn () => app(RecordStockLoss::class)->execute($this->container, '1000.001', StockMovementReason::Spillage))
            ->toThrow(InsufficientStockException::class);

        expect(trashedOf($this->container))->toBe(0.0)
            ->and(containerOnHand($this->container))->toBe('1000.000');
    });
});

describe('closing an empty container', function () {
    it('books the remainder as lost and closes the container', function () {
        app(RecordStockLoss::class)->execute($this->container, 100, StockMovementReason::Moisture);

        $loss = app(CloseEmptyContainer::class)->execute($this->container, StockMovementReason::FillVariance, actor: operatorUser());

        $bag = StockContainer::query()->find($this->container->id);
        expect($loss->reason)->toBe(StockMovementReason::FillVariance)
            ->and($loss->entries->pluck('quantity')->all())->toBe(['-900.000', '900.000'])
            ->and(containerOnHand($bag))->toBe('0.000')
            ->and($bag->status)->toBe(ContainerStatus::Closed)
            ->and(trashedOf($bag))->toBe(1000.0);
    });

    it('drains a quarantined container', function () {
        $held = receivedContainer(approved: false);

        app(CloseEmptyContainer::class)->execute($held);

        expect(containerOnHand($held, LocationCode::Quarantine))->toBe('0.000')
            ->and(StockContainer::query()->find($held->id)->status)->toBe(ContainerStatus::Closed);
    });

    it('does nothing for a container that is already closed', function () {
        app(CloseEmptyContainer::class)->execute($this->container);

        expect(app(CloseEmptyContainer::class)->execute($this->container))->toBeNull()
            ->and(lossesOf($this->container))->toBe(1);
    });

    it('closes a container the ledger already shows as empty without a document', function () {
        app(RecordStockLoss::class)->execute($this->container, 1000, StockMovementReason::Expired);

        expect(app(CloseEmptyContainer::class)->execute($this->container))->toBeNull()
            ->and(StockContainer::query()->find($this->container->id)->status)->toBe(ContainerStatus::Empty)
            ->and(lossesOf($this->container))->toBe(1);
    });

    it('closes a container received before the ledger without posting', function () {
        $legacy = containerOf($this->materialA, 500);

        expect(app(CloseEmptyContainer::class)->execute($legacy))->toBeNull()
            ->and(StockContainer::query()->find($legacy->id)->status)->toBe(ContainerStatus::Empty);
    });

    it('rejects reasons that cannot close a container', function () {
        expect(fn () => app(CloseEmptyContainer::class)->execute($this->container, StockMovementReason::InventoryCount))
            ->toThrow(DomainException::class, 'kein Grund');

        expect($this->container->fresh()->isOpen())->toBeTrue();
    });
});

describe('correcting stock', function () {
    it('books found surplus into the warehouse', function () {
        $adjustment = app(PostInventoryAdjustment::class)->execute($this->container, 50, note: 'Inventur 2026');

        expect($adjustment->type)->toBe(StockDocumentType::Adjustment)
            ->and($adjustment->reason)->toBe(StockMovementReason::InventoryCount)
            ->and($adjustment->entries->pluck('location_id')->all())->toBe([locationId(LocationCode::Adjustment), locationId(LocationCode::Warehouse)])
            ->and(containerOnHand($this->container))->toBe('1050.000');
    });

    it('books a shortage out of the warehouse', function () {
        app(PostInventoryAdjustment::class)->execute($this->container, '-30.25', StockMovementReason::Moisture);

        expect(containerOnHand($this->container))->toBe('969.750');
    });

    it('corrects quarantined stock', function () {
        $held = receivedContainer(approved: false);

        app(PostInventoryAdjustment::class)->execute($held, -10, location: LocationCode::Quarantine);

        expect(containerOnHand($held, LocationCode::Quarantine))->toBe('990.000');
    });

    it('rejects a zero correction', function () {
        expect(fn () => app(PostInventoryAdjustment::class)->execute($this->container, '0.0004'))
            ->toThrow(DomainException::class, 'ungleich null');
    });

    it('cannot correct below zero', function () {
        expect(fn () => app(PostInventoryAdjustment::class)->execute($this->container, -1001))
            ->toThrow(InsufficientStockException::class);
    });

    it('only corrects lager or quarantine', function () {
        expect(fn () => app(PostInventoryAdjustment::class)->execute($this->container, 5, location: LocationCode::Scrap))
            ->toThrow(DomainException::class, 'Lager oder Quarantäne');
    });
});

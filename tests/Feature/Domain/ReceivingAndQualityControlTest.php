<?php

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Actions\AddContainersToDelivery;
use App\Domain\Stock\Actions\ApproveDeliveryInspection;
use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\Actions\ReleaseLot;
use App\Domain\Stock\Actions\UpdateDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\DTOs\StockDocumentDraft;
use App\Domain\Stock\DTOs\StockTransferLine;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Services\InventoryLedger;
use App\Models\BioInspector;
use App\Models\Certificate;
use App\Models\Delivery;
use App\Models\Supplier;
use Carbon\CarbonImmutable;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-04 09:00:00');

    $this->alpha = Supplier::factory()->create(['shortname' => 'Alpha Supply']);
    $this->other = Supplier::factory()->create(['shortname' => 'Beta Supply']);

    certifySupplier($this->alpha, 'CERT-2026-A', '2026-01-01', '2026-12-31');
    certifySupplier($this->other, 'CERT-2026-B', '2026-01-01', '2026-12-31');

    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * Give a supplier a certificate valid between two dates.
 */
function certifySupplier(Supplier $supplier, string $number, string $from, string $until): Certificate
{
    return Certificate::factory()->for($supplier)->create([
        'bio_inspector_id' => BioInspector::factory()->create(['label' => 'DE-ÖKO-039'])->id,
        'certificate_number' => $number,
        'valid_from' => $from,
        'valid_until' => $until,
        'issued_at' => $from,
    ]);
}

function containerInput(Item $material, string $charge, int|string $grams = 1000): ReceivedContainerInput
{
    return new ReceivedContainerInput(itemId: $material->id, charge: $charge, quantity: $grams, specification: 'geschnitten');
}

/**
 * @param  list<ReceivedContainerInput>  $containers
 */
function receiveGoods(Supplier $supplier, bool $approved, array $containers = [], string $date = '2026-11-02'): Delivery
{
    return app(ReceiveDelivery::class)->execute(
        supplierId: $supplier->id,
        deliveredDate: CarbonImmutable::parse($date),
        bioInspection: ['approved' => $approved, 'date' => $date],
        containers: $containers,
        recipientUserId: operatorUser()->id,
        actor: operatorUser(),
    );
}

function containerOfCharge(Delivery $delivery, string $charge): StockContainer
{
    return StockContainer::query()->where('delivery_id', $delivery->id)->where('charge', $charge)->firstOrFail();
}

function issueFromWarehouse(StockContainer $bag, int $grams): StockDocument
{
    return app(InventoryLedger::class)->post(new StockDocumentDraft(
        type: StockDocumentType::ProductionIssue,
        occurredAt: now(),
        lines: [new StockTransferLine(
            $bag->item_id, $grams, locationId(LocationCode::Warehouse), locationId(LocationCode::Production), $bag->lot_id, $bag->id,
        )],
    ));
}

describe('receiving a delivery', function () {
    it('receives a released delivery into the warehouse with one receipt', function () {
        $delivery = receiveGoods($this->alpha, approved: true, containers: [
            containerInput($this->materialA, ' K-1 ', 1000),
            containerInput($this->materialB, 'M-1', 500),
        ]);

        $materialA = containerOfCharge($delivery, 'K-1');
        $receipt = StockDocument::sole();

        expect($delivery->containers)->toHaveCount(2)
            ->and($delivery->user_id)->toBe(operatorUser()->id)
            ->and($materialA->lot->status)->toBe(LotStatus::Unrestricted)
            ->and($materialA->lot->supplier_lot_number)->toBe('K-1')
            ->and($materialA->initial_quantity)->toBe('1000.000')
            ->and($materialA->bestbefore->toDateString())->toBe('2028-12-04')
            ->and($receipt->type)->toBe(StockDocumentType::Receipt)
            ->and($receipt->occurred_at->toDateString())->toBe('2026-11-02')
            ->and($receipt->reference->is($delivery))->toBeTrue()
            ->and($receipt->actor->is(operatorUser()))->toBeTrue()
            ->and($receipt->entries)->toHaveCount(4)
            ->and(containerOnHand($materialA))->toBe('1000.000')
            ->and(containerOnHand(containerOfCharge($delivery, 'M-1')))->toBe('500.000');
    });

    it('freezes the supplier certificate onto the delivery', function () {
        $delivery = receiveGoods($this->alpha, approved: true, containers: [containerInput($this->materialA, 'K-1')]);

        expect($delivery->certificateSummary()['certificate_number'])->toBe('CERT-2026-A')
            ->and($delivery->frozenOekoCode())->toBe('DE-ÖKO-039');
    });

    it('records a delivery without containers and posts nothing', function () {
        $delivery = receiveGoods($this->alpha, approved: false);

        expect($delivery->containers)->toBeEmpty()
            ->and(StockDocument::count())->toBe(0)
            ->and($delivery->certificateSummary())->not->toBeNull();
    });

    it('holds an unreleased delivery in quarantine where it cannot be consumed', function () {
        $delivery = receiveGoods($this->alpha, approved: false, containers: [containerInput($this->materialA, 'K-1')]);
        $bag = containerOfCharge($delivery, 'K-1');

        expect($bag->lot->status)->toBe(LotStatus::QualityInspection)
            ->and(containerOnHand($bag, LocationCode::Quarantine))->toBe('1000.000')
            ->and(containerOnHand($bag))->toBe('0.000')
            ->and(fn () => issueFromWarehouse($bag, 10))->toThrow(DomainException::class, 'cannot be consumed');
    });

    it('rejects containers without charge, weight or whole grams before writing anything', function (Closure $containers, string $message) {
        $delivery = receiveGoods($this->alpha, approved: true);

        expect(fn () => app(AddContainersToDelivery::class)->execute($delivery, $containers()))
            ->toThrow(DomainException::class, $message);

        expect(StockContainer::count())->toBe(0)
            ->and(StockDocument::count())->toBe(0);
    })->with([
        'no containers' => [fn () => [], 'keine Gebinde'],
        'blank charge' => [fn () => [containerInput(test()->materialA, '  ')], 'Die Charge fehlt'],
        'zero weight' => [fn () => [containerInput(test()->materialA, 'K-1', 0)], 'positive ganze Zahl'],
        'fractional grams' => [fn () => [containerInput(test()->materialA, 'K-1', '999.5')], 'positive ganze Zahl'],
    ]);
});

describe('adding containers to a delivery', function () {
    it('receives into the warehouse when the delivery is released', function () {
        $delivery = receiveGoods($this->alpha, approved: true);

        $containers = app(AddContainersToDelivery::class)->execute($delivery, [containerInput($this->materialA, 'K-2', 2000)]);

        expect($containers)->toHaveCount(1)
            ->and(containerOnHand($containers->first()))->toBe('2000.000');
    });

    it('receives into quarantine when the delivery is not released', function () {
        $delivery = receiveGoods($this->alpha, approved: false);

        $bag = app(AddContainersToDelivery::class)->execute($delivery, [containerInput($this->materialA, 'K-2')])->first();

        expect(containerOnHand($bag, LocationCode::Quarantine))->toBe('1000.000');
    });

    it('keeps a blocked lot in quarantine even on a released delivery', function () {
        $first = receiveGoods($this->alpha, approved: true, containers: [containerInput($this->materialA, 'K-3')]);
        app(BlockLot::class)->execute(containerOfCharge($first, 'K-3')->lot, 'Schädlingsbefall');

        $later = receiveGoods($this->alpha, approved: true, containers: [containerInput($this->materialA, 'K-3', 500)], date: '2026-11-20');
        $bag = containerOfCharge($later, 'K-3');

        expect($bag->lot->status)->toBe(LotStatus::Blocked)
            ->and(containerOnHand($bag, LocationCode::Quarantine))->toBe('500.000')
            ->and(containerOnHand($bag))->toBe('0.000');
    });
});

describe('approving the inbound inspection', function () {
    it('releases the lots and moves the delivery from quarantine to the warehouse', function () {
        $delivery = receiveGoods($this->alpha, approved: false, containers: [
            containerInput($this->materialA, 'K-1'),
            containerInput($this->materialB, 'M-1', 400),
        ]);

        $transfer = app(ApproveDeliveryInspection::class)->execute($delivery, operatorUser());

        $materialA = containerOfCharge($delivery, 'K-1');
        expect($delivery->fresh()->bioInspection()->isApproved())->toBeTrue()
            ->and($delivery->fresh()->bio_inspection['date'])->toBe('2026-11-02')
            ->and($materialA->lot->status)->toBe(LotStatus::Unrestricted)
            ->and($transfer->type)->toBe(StockDocumentType::Transfer)
            ->and($transfer->note)->toBe('Wareneingang freigegeben')
            ->and($transfer->entries)->toHaveCount(4)
            ->and(containerOnHand($materialA))->toBe('1000.000')
            ->and(containerOnHand($materialA, LocationCode::Quarantine))->toBe('0.000')
            ->and(containerOnHand(containerOfCharge($delivery, 'M-1')))->toBe('400.000');
    });

    it('leaves a blocked lot in quarantine', function () {
        $delivery = receiveGoods($this->alpha, approved: false, containers: [
            containerInput($this->materialA, 'K-1'),
            containerInput($this->materialB, 'M-1'),
        ]);
        $blocked = containerOfCharge($delivery, 'M-1');
        app(BlockLot::class)->execute($blocked->lot, 'Feuchtigkeit');

        app(ApproveDeliveryInspection::class)->execute($delivery);

        expect($blocked->lot->fresh()->status)->toBe(LotStatus::Blocked)
            ->and(containerOnHand($blocked, LocationCode::Quarantine))->toBe('1000.000')
            ->and(containerOnHand(containerOfCharge($delivery, 'K-1')))->toBe('1000.000');
    });

    it('posts nothing when nothing waits in quarantine', function () {
        $delivery = receiveGoods($this->alpha, approved: false);

        expect(app(ApproveDeliveryInspection::class)->execute($delivery))->toBeNull()
            ->and($delivery->fresh()->bioInspection()->isApproved())->toBeTrue();
    });
});

describe('updating a delivery', function () {
    it('refuses to change the supplier once containers were received', function () {
        $delivery = receiveGoods($this->alpha, approved: true, containers: [containerInput($this->materialA, 'K-1')]);

        expect(fn () => app(UpdateDelivery::class)->execute($delivery, ['supplier_id' => $this->other->id]))
            ->toThrow(DomainException::class, 'Der Lieferant kann nicht geändert werden');

        expect($delivery->fresh()->supplier_id)->toBe($this->alpha->id);
    });

    it('changes the supplier of an empty delivery and re-freezes the certificate', function () {
        $delivery = receiveGoods($this->alpha, approved: false);

        $updated = app(UpdateDelivery::class)->execute($delivery, ['supplier_id' => $this->other->id]);

        expect($updated->supplier_id)->toBe($this->other->id)
            ->and($updated->certificateSummary()['certificate_number'])->toBe('CERT-2026-B');
    });

    it('re-freezes the certificate when the delivery date moves', function () {
        certifySupplier($this->alpha, 'CERT-2027-A', '2027-01-01', '2027-12-31');
        $delivery = receiveGoods($this->alpha, approved: false);

        $moved = app(UpdateDelivery::class)->execute($delivery, ['delivered_date' => '2027-02-01']);
        $uncovered = app(UpdateDelivery::class)->execute($moved, ['delivered_date' => '2028-02-01']);

        expect($moved->certificateSummary()['certificate_number'])->toBe('CERT-2027-A')
            ->and($uncovered->certificateSummary())->toBeNull();
    });

    it('attaches a certificate that was added after the delivery', function () {
        $delivery = receiveGoods($this->alpha, approved: false, date: '2025-06-01');
        expect($delivery->certificateSummary())->toBeNull();

        certifySupplier($this->alpha, 'CERT-2025-A', '2025-01-01', '2025-12-31');
        $updated = app(UpdateDelivery::class)->execute($delivery, ['user_id' => operatorUser()->id]);

        expect($updated->certificateSummary()['certificate_number'])->toBe('CERT-2025-A');
    });

    it('releases the goods when the inspection is approved', function () {
        $delivery = receiveGoods($this->alpha, approved: false, containers: [containerInput($this->materialA, 'K-1')]);

        app(UpdateDelivery::class)->execute($delivery, ['bio_inspection' => ['approved' => true, 'damaged' => false]], operatorUser());

        $bag = containerOfCharge($delivery, 'K-1');
        expect(containerOnHand($bag))->toBe('1000.000')
            ->and($bag->lot->status)->toBe(LotStatus::Unrestricted)
            ->and(StockDocument::where('type', StockDocumentType::Transfer->value)->sole()->actor->is(operatorUser()))->toBeTrue();
    });

    it('does not release again when an approved delivery is saved', function () {
        $delivery = receiveGoods($this->alpha, approved: true, containers: [containerInput($this->materialA, 'K-1')]);

        app(UpdateDelivery::class)->execute($delivery, ['bio_inspection' => ['approved' => true, 'notes' => 'ok']]);

        expect(StockDocument::count())->toBe(1);
    });
});

describe('blocking and releasing a lot', function () {
    beforeEach(function () {
        $this->first = receiveGoods($this->alpha, approved: true, containers: [containerInput($this->materialA, 'K-1')]);
        $this->second = receiveGoods($this->alpha, approved: true, containers: [containerInput($this->materialA, 'K-1', 600)], date: '2026-11-15');
        $this->lot = containerOfCharge($this->first, 'K-1')->lot;
    });

    it('moves every container of a blocked lot into quarantine and stops consumption', function () {
        $transfer = app(BlockLot::class)->execute($this->lot, 'Pestizidbefund', operatorUser());

        $bag = containerOfCharge($this->first, 'K-1');
        expect($this->lot->fresh()->status)->toBe(LotStatus::Blocked)
            ->and($this->lot->fresh()->notes)->toBe('[2026-12-04 09:00] Gesperrt: Pestizidbefund')
            ->and($transfer->note)->toBe('Pestizidbefund')
            ->and($transfer->reference->is($this->lot))->toBeTrue()
            ->and($transfer->entries)->toHaveCount(4)
            ->and(containerOnHand($bag, LocationCode::Quarantine))->toBe('1000.000')
            ->and(containerOnHand(containerOfCharge($this->second, 'K-1'), LocationCode::Quarantine))->toBe('600.000')
            ->and(fn () => issueFromWarehouse($bag, 1))->toThrow(DomainException::class);
    });

    it('needs a reason to block', function () {
        expect(fn () => app(BlockLot::class)->execute($this->lot, '  '))->toThrow(DomainException::class, 'Grund');

        expect($this->lot->fresh()->status)->toBe(LotStatus::Unrestricted);
    });

    it('returns the stock to the warehouse on release', function () {
        app(BlockLot::class)->execute($this->lot, 'Verdacht');

        $transfer = app(ReleaseLot::class)->execute($this->lot, 'Laborbefund negativ');

        $bag = containerOfCharge($this->first, 'K-1');
        expect($this->lot->fresh()->status)->toBe(LotStatus::Unrestricted)
            ->and($this->lot->fresh()->notes)->toContain('Freigegeben: Laborbefund negativ')
            ->and($transfer->note)->toBe('Laborbefund negativ')
            ->and(containerOnHand($bag))->toBe('1000.000')
            ->and(containerOnHand(containerOfCharge($this->second, 'K-1')))->toBe('600.000');

        issueFromWarehouse($bag, 100);
    });

    it('posts nothing when releasing a lot with no quarantined stock', function () {
        expect(app(ReleaseLot::class)->execute($this->lot))->toBeNull();
    });
});

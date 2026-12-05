<?php

use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LotStatus;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Domain\Stock\Services\StockQuery;
use App\Filament\Resources\Containers\Pages\EditContainer;
use App\Filament\Resources\Deliveries\Pages\CreateDelivery;
use App\Filament\Resources\Deliveries\Pages\EditDelivery;
use App\Filament\Resources\Deliveries\RelationManagers\ContainersRelationManager;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\AddContainersToDeliveryTool;
use App\Mcp\Tools\CloseContainersTool;
use App\Mcp\Tools\CreateDeliveryTool;
use App\Models\BioInspector;
use App\Models\Certificate;
use App\Models\Delivery;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-04 09:00:00');

    $this->alpha = Supplier::factory()->create(['shortname' => 'Alpha Supply']);
    Certificate::factory()->for($this->alpha)->create([
        'bio_inspector_id' => BioInspector::factory()->create(['label' => 'DE-ÖKO-039'])->id,
        'certificate_number' => 'CERT-2026-A',
        'valid_from' => '2026-01-01',
        'valid_until' => '2026-12-31',
        'issued_at' => '2026-01-01',
    ]);
    $this->materialA = materialNamed('Material A');
    $this->operator = operatorUser();
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * A delivery with one 1000 g Material A container, released or held.
 */
function stockedDelivery(bool $approved, string $charge = 'K-1'): Delivery
{
    return app(ReceiveDelivery::class)->execute(
        supplierId: test()->alpha->id,
        deliveredDate: CarbonImmutable::parse('2026-11-02'),
        bioInspection: ['approved' => $approved, 'date' => '2026-11-02'],
        containers: [new ReceivedContainerInput(itemId: test()->materialA->id, charge: $charge, quantity: 1000)],
        recipientUserId: operatorUser()->id,
    );
}

function containersOf(Delivery $delivery): Testable
{
    return Livewire::test(ContainersRelationManager::class, ['ownerRecord' => $delivery, 'pageClass' => EditDelivery::class]);
}

function bagPage(StockContainer $bag): Testable
{
    return Livewire::test(EditContainer::class, ['record' => $bag->id]);
}

describe('mcp tools', function () {
    it('receives a created delivery into quarantine as the calling user', function () {
        $user = User::create(['name' => 'Agentin', 'email' => 'agentin@example.test', 'password' => bcrypt('secret')]);

        KisServer::actingAs($user)->tool(CreateDeliveryTool::class, [
            'supplier' => 'Alpha Supply',
            'delivered_date' => '2026-11-02',
            'containers' => [['item' => 'Material A', 'charge' => 'CH-1', 'size_grams' => 2500]],
        ])->assertOk()->assertSee('CERT-2026-A');

        $delivery = Delivery::sole();
        $receipt = StockDocument::sole();
        $bag = $delivery->containers->first();

        expect($delivery->user_id)->toBe($user->id)
            ->and($delivery->frozenOekoCode())->toBe('DE-ÖKO-039')
            ->and($receipt->actor_source)->toBe(ActorSource::Mcp)
            ->and($receipt->actor_id)->toBe($user->id)
            ->and(containerOnHand($bag, LocationCode::Quarantine))->toBe('2500.000')
            ->and($bag->lot->status)->toBe(LotStatus::QualityInspection);
    });

    it('falls back to the first user as recipient without a caller', function () {
        KisServer::tool(CreateDeliveryTool::class, [
            'supplier' => 'Alpha Supply',
            'delivered_date' => '2026-11-02',
            'containers' => [['item' => 'Material A', 'charge' => 'CH-1', 'size_grams' => 1000]],
        ])->assertOk();

        expect(Delivery::sole()->user_id)->toBe($this->operator->id)
            ->and(StockDocument::sole()->actor_id)->toBeNull();
    });

    it('reports containers that are not whole grams without creating anything', function () {
        KisServer::tool(CreateDeliveryTool::class, [
            'supplier' => 'Alpha Supply',
            'delivered_date' => '2026-11-02',
            'containers' => [['item' => 'Material A', 'charge' => 'CH-1', 'size_grams' => 999.5]],
        ])->assertHasErrors(['Gebinde 1: Die Gebindegröße muss eine positive ganze Zahl sein, nicht 999.5.']);

        expect(Delivery::count())->toBe(0)
            ->and(StockContainer::count())->toBe(0);
    });

    it('receives added containers through the ledger', function () {
        $delivery = stockedDelivery(approved: true);

        KisServer::actingAs($this->operator)->tool(AddContainersToDeliveryTool::class, [
            'delivery_id' => $delivery->id,
            'containers' => [['item' => 'Material A', 'charge' => 'K-2', 'size_grams' => 750]],
        ])->assertOk()->assertSee('Added 1 Gebinde');

        $receipt = StockDocument::latest('id')->first();
        $bag = StockContainer::where('charge', 'K-2')->sole();

        expect($receipt->actor_source)->toBe(ActorSource::Mcp)
            ->and($receipt->actor_id)->toBe($this->operator->id)
            ->and(containerOnHand($bag))->toBe('750.000');
    });

    it('discards containers through the ledger', function () {
        $bag = stockedDelivery(approved: true)->containers->first();

        KisServer::actingAs($this->operator)->tool(CloseContainersTool::class, ['container_ids' => [$bag->id]])
            ->assertOk()
            ->assertSee('Entsorgt (1)');

        $loss = StockDocument::where('type', StockDocumentType::Loss->value)->sole();

        expect($loss->reason)->toBe(StockMovementReason::Discard)
            ->and($loss->actor_source)->toBe(ActorSource::Mcp)
            ->and(containerOnHand($bag))->toBe('0.000')
            ->and(StockContainer::query()->find($bag->id)->isOpen())->toBeFalse();
    });
});

describe('delivery pages', function () {
    beforeEach(function () {
        $this->actingAs($this->operator);
    });

    it('creates a delivery with its frozen certificate', function () {
        Livewire::test(CreateDelivery::class)
            ->fillForm([
                'delivered_date' => '2026-11-02',
                'user_id' => $this->operator->id,
                'supplier_id' => $this->alpha->id,
                'bio_inspection.date' => '2026-11-02',
                'bio_inspection.approved' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $delivery = Delivery::sole();

        expect($delivery->supplier_id)->toBe($this->alpha->id)
            ->and($delivery->bioInspection()->isApproved())->toBeFalse()
            ->and($delivery->certificateSummary()['certificate_number'])->toBe('CERT-2026-A');
    });

    it('releases quarantined containers when the inspection is approved', function () {
        $delivery = stockedDelivery(approved: false);

        Livewire::test(EditDelivery::class, ['record' => $delivery->id])
            ->fillForm(['bio_inspection.approved' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $bag = $delivery->containers->first();
        $transfer = StockDocument::where('type', StockDocumentType::Transfer->value)->sole();

        expect(containerOnHand($bag))->toBe('1000.000')
            ->and($transfer->actor_id)->toBe($this->operator->id)
            ->and($transfer->actor_source)->toBe(ActorSource::Ui);
    });

    it('locks the supplier and hides delete once containers exist', function () {
        Livewire::test(EditDelivery::class, ['record' => stockedDelivery(approved: true)->id])
            ->assertFormFieldIsDisabled('supplier_id')
            ->assertActionHidden('delete');
    });

    it('hides delete once one of its containers fed production', function () {
        $delivery = stockedDelivery(approved: true);
        $product = publishedProduct('Product A', [$this->materialA->id => 100]);
        postedBatch('2026-11-03', $product, [$product->variants->first()->id => 1], [$delivery->containers->first()->id => 100]);

        Livewire::test(EditDelivery::class, ['record' => $delivery->id])
            ->assertActionHidden('delete');
    });

    it('lets an empty delivery change supplier and be deleted', function () {
        $delivery = app(ReceiveDelivery::class)->execute($this->alpha->id, CarbonImmutable::parse('2026-11-02'), ['approved' => true], recipientUserId: $this->operator->id);

        Livewire::test(EditDelivery::class, ['record' => $delivery->id])
            ->assertFormFieldIsEnabled('supplier_id')
            ->assertActionVisible('delete');
    });
});

describe('delivery containers', function () {
    beforeEach(function () {
        $this->actingAs($this->operator);
        $this->delivery = stockedDelivery(approved: true);
    });

    it('receives a new container through the ledger', function () {
        containersOf($this->delivery)
            ->callAction(TestAction::make('create')->table(), [
                'item_id' => $this->materialA->id,
                'specification' => 'geschnitten',
                'charge' => 'K-9',
                'initial_quantity' => 1500,
                'bestbefore' => '2028-06-30',
                'bio' => true,
            ])
            ->assertHasNoFormErrors();

        $bag = StockContainer::where('charge', 'K-9')->sole();

        expect($bag->delivery_id)->toBe($this->delivery->id)
            ->and($bag->bestbefore->toDateString())->toBe('2028-06-30')
            ->and(containerOnHand($bag))->toBe('1500.000')
            ->and(StockDocument::latest('id')->first()->actor_id)->toBe($this->operator->id);
    });

    it('discards a container through the ledger', function () {
        $bag = $this->delivery->containers->first();

        containersOf($this->delivery)->callAction(TestAction::make('discard')->table($bag));

        expect(containerOnHand($bag))->toBe('0.000')
            ->and(StockContainer::query()->find($bag->id)->isOpen())->toBeFalse();
    });

    it('locks material, lot number and size of a received container and offers no delete', function () {
        $bag = $this->delivery->containers->first();

        containersOf($this->delivery)
            ->mountAction(TestAction::make('edit')->table($bag))
            ->assertFormFieldIsDisabled('item_id')
            ->assertFormFieldIsDisabled('charge')
            ->assertFormFieldIsDisabled('initial_quantity')
            ->assertFormFieldIsEnabled('bestbefore');

        app(CloseEmptyContainer::class)->execute($bag);

        containersOf($this->delivery)
            ->assertActionHidden(TestAction::make('discard')->table($bag))
            ->assertActionDoesNotExist(TestAction::make('delete')->table($bag));
    });
});

describe('bag page', function () {
    beforeEach(function () {
        $this->actingAs($this->operator);
        $this->bag = stockedDelivery(approved: true)->containers->first();
    });

    it('closes an empty container as fill variance', function () {
        bagPage($this->bag)->callAction('closeEmpty')->assertNotified('Gebinde geschlossen');

        $loss = StockDocument::where('type', StockDocumentType::Loss->value)->sole();

        expect($loss->reason)->toBe(StockMovementReason::FillVariance)
            ->and(containerOnHand($this->bag))->toBe('0.000')
            ->and(StockContainer::query()->find($this->bag->id)->isOpen())->toBeFalse();
    });

    it('books a loss', function () {
        bagPage($this->bag)
            ->callAction('recordLoss', [
                'quantity' => 40,
                'reason' => StockMovementReason::Sample->value,
                'occurred_at' => '2026-12-03 10:00:00',
                'note' => 'Laborprobe',
            ])
            ->assertNotified('Verlust gebucht');

        $loss = StockDocument::where('type', StockDocumentType::Loss->value)->sole();

        expect($loss->reason)->toBe(StockMovementReason::Sample)
            ->and($loss->occurred_at->toDateTimeString())->toBe('2026-12-03 10:00:00')
            ->and($loss->note)->toBe('Laborprobe')
            ->and(containerOnHand($this->bag))->toBe('960.000')
            ->and(app(StockQuery::class)->containerBreakdown([$this->bag->id])->first()->trashed)->toBe(40.0);
    });

    it('reports a loss larger than the container instead of failing', function () {
        bagPage($this->bag)
            ->callAction('recordLoss', [
                'quantity' => 1500,
                'reason' => StockMovementReason::Spillage->value,
                'occurred_at' => '2026-12-03 10:00:00',
            ])
            ->assertNotified('Buchung nicht möglich');

        expect(containerOnHand($this->bag))->toBe('1000.000');
    });

    it('corrects the stock', function () {
        bagPage($this->bag)
            ->callAction('adjustStock', [
                'delta' => -25,
                'reason' => StockMovementReason::InventoryCount->value,
                'occurred_at' => '2026-12-03 10:00:00',
            ])
            ->assertNotified('Bestand korrigiert');

        expect(containerOnHand($this->bag))->toBe('975.000');
    });

    it('blocks and releases the lot', function () {
        bagPage($this->bag)
            ->assertActionHidden('releaseLot')
            ->callAction('blockLot', ['reason' => 'Fremdkörper gefunden'])
            ->assertNotified('Charge gesperrt');

        expect($this->bag->lot->fresh()->status)->toBe(LotStatus::Blocked)
            ->and(containerOnHand($this->bag, LocationCode::Quarantine))->toBe('1000.000');

        bagPage($this->bag)
            ->assertActionHidden('blockLot')
            ->callAction('releaseLot', ['note' => 'Nachkontrolle ok'])
            ->assertNotified('Charge freigegeben');

        expect($this->bag->lot->fresh()->status)->toBe(LotStatus::Unrestricted)
            ->and(containerOnHand($this->bag))->toBe('1000.000');
    });

    it('offers release for a lot held in quality inspection', function () {
        $held = stockedDelivery(approved: false, charge: 'K-2')->containers->first();

        bagPage($held)->assertActionVisible('releaseLot')->assertActionVisible('blockLot');
    });

    it('locks the accounting fields of a received container', function () {
        bagPage($this->bag)
            ->assertFormFieldIsDisabled('item_id')
            ->assertFormFieldIsDisabled('charge')
            ->assertFormFieldIsDisabled('initial_quantity')
            ->assertFormFieldIsEnabled('specification')
            ->assertFormFieldIsEnabled('bestbefore');
    });

    it('keeps the steaming date in the metadata', function () {
        bagPage($this->bag)
            ->fillForm(['specification' => 'geschnitten', 'steamed' => '2026-10-01'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->bag->fresh()->metadata)->toBe(['steamed' => '2026-10-01'])
            ->and($this->bag->fresh()->steamed->toDateString())->toBe('2026-10-01');
    });

    it('hides the stock actions on a closed container', function () {
        app(CloseEmptyContainer::class)->execute($this->bag);

        bagPage($this->bag)
            ->assertActionHidden('closeEmpty')
            ->assertActionHidden('recordLoss')
            ->assertActionHidden('adjustStock')
            ->assertActionHidden('discard');
    });
});

<?php

use App\Domain\Reporting\DTOs\MassBalanceRow;
use App\Domain\Reporting\Services\MassBalanceReport;
use App\Domain\Stock\Actions\ApproveDeliveryInspection;
use App\Domain\Stock\Actions\BlockLot;
use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Actions\PostInventoryAdjustment;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Services\StockQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');
    $this->product = publishedProduct('Product A', [$this->materialA->id => 100]);

    [$this->first, $this->second] = receivedOn('2026-03-01', [
        [$this->materialA, 'A-1', 1000],
        [$this->materialA, 'A-2', 600],
    ])->all();
    $this->quarantined = receivedOn('2026-03-02', [[$this->materialB, 'B-1', 400]], inspection: ['approved' => false])->first();

    $this->query = app(StockQuery::class);
});

afterEach(function () {
    expectLedgerReconciles();
});

describe('stock per item', function () {
    it('splits unrestricted, quarantined and total stock per item', function () {
        $stock = $this->query->onHandByItem();

        expect($stock->get($this->materialA->id))->toMatchArray(['unrestricted' => 1600.0, 'quarantined' => 0.0])
            ->and($stock->get($this->materialB->id))->toMatchArray(['unrestricted' => 0.0, 'quarantined' => 400.0])
            ->and($stock->get($this->materialB->id)->total())->toBe(400.0);
    });

    it('moves stock out of quarantine once the delivery is released', function () {
        app(ApproveDeliveryInspection::class)->execute($this->quarantined->delivery);

        expect($this->query->onHandByItem([$this->materialB->id])->first())
            ->toMatchArray(['unrestricted' => 400.0, 'quarantined' => 0.0]);
    });

    it('moves a blocked lot back into quarantine', function () {
        app(BlockLot::class)->execute($this->first->lot, 'Laborbefund');

        expect($this->query->onHandByItem([$this->materialA->id])->first())
            ->toMatchArray(['unrestricted' => 600.0, 'quarantined' => 1000.0]);
    });

    it('sums one location or a whole location type', function () {
        expect($this->query->quantityByItem(LocationCode::Quarantine)->all())->toBe([$this->materialB->id => 400.0])
            ->and($this->query->quantityByItem(LocationType::Internal)->get($this->materialA->id))->toBe(1600.0);
    });

    it('reads every item in a fixed number of queries', function () {
        foreach (range(1, 5) as $i) {
            receivedOn('2026-03-03', [[materialNamed("Material X{$i}"), "X-{$i}", 100]]);
        }

        $containerIds = StockContainer::query()->pluck('id');

        DB::enableQueryLog();
        $this->query->onHandByItem();
        $this->query->containerBreakdown($containerIds);

        expect(DB::getQueryLog())->toHaveCount(4);
    });
});

describe('stock per container', function () {
    it('reads the live remainder of each container', function () {
        postedBatch('2026-03-10', $this->product, [$this->product->variants->first()->id => 3], [$this->first->id => 300]);

        expect($this->query->onHandByContainer([$this->first->id, $this->second->id, $this->quarantined->id])->all())->toBe([
            $this->first->id => 700.0,
            $this->second->id => 600.0,
            $this->quarantined->id => 400.0,
        ])->and($this->query->onHandByContainer([$this->quarantined->id], LocationCode::Warehouse)->all())->toBe([$this->quarantined->id => 0.0]);
    });

    it('breaks a container down into trashed, used and free from the ledger alone', function () {
        postedBatch('2026-03-10', $this->product, [$this->product->variants->first()->id => 3], [$this->first->id => 300]);
        app(RecordStockLoss::class)->execute($this->first, 20, StockMovementReason::Spillage);
        app(PostInventoryAdjustment::class)->execute($this->first, -5);

        expect($this->query->containerBreakdown([$this->first->id])->first()->toArray())
            ->toBe(['total' => 1000.0, 'trashed' => 20.0, 'used' => 305.0, 'free' => 675.0]);
    });

    it('nets a reversed loss out of the trashed share', function () {
        $loss = app(RecordStockLoss::class)->execute($this->second, 50, StockMovementReason::Sample);
        app(InventoryLedger::class)->reverse($loss);

        expect($this->query->containerBreakdown([$this->second->id])->first()->trashed)->toBe(0.0);
    });

    it('knows when a container was last drawn from', function () {
        postedBatch('2026-03-10', $this->product, [$this->product->variants->first()->id => 1], [$this->first->id => 100]);
        postedBatch('2026-03-20', $this->product, [$this->product->variants->first()->id => 1], [$this->first->id => 100]);

        expect($this->query->lastIssuedAtByContainer([$this->first->id, $this->second->id])->map->toDateString()->all())
            ->toBe([$this->first->id => '2026-03-20']);
    });
});

describe('period mass balance', function () {
    beforeEach(function () {
        postedBatch('2026-04-05', $this->product, [$this->product->variants->first()->id => 2], [$this->first->id => 200]);
        app(RecordStockLoss::class)->execute($this->second, 30, StockMovementReason::Moisture, CarbonImmutable::parse('2026-04-10'));
        app(PostInventoryAdjustment::class)->execute($this->second, -10, occurredAt: CarbonImmutable::parse('2026-04-20'));
        receivedOn('2026-05-02', [[$this->materialA, 'A-3', 500]]);
        app(CloseEmptyContainer::class)->execute($this->first, occurredAt: CarbonImmutable::parse('2026-05-15'));
    });

    it('rolls opening, receipts, consumption, losses and corrections into the closing stock', function () {
        $row = MassBalanceReport::between('2026-04-01', '2026-04-30')->rows()->firstWhere('itemId', $this->materialA->id);

        expect($row->toArray())->toMatchArray([
            'opening' => 1600.0,
            'receipts' => 0.0,
            'consumption' => 200.0,
            'losses' => 30.0,
            'adjustments' => -10.0,
            'closing' => 1360.0,
            'plausible' => true,
        ]);
    });

    it('chains periods: one closing is the next opening', function () {
        $april = MassBalanceReport::between('2026-04-01', '2026-04-30')->rows()->firstWhere('itemId', $this->materialA->id);
        $may = MassBalanceReport::between('2026-05-01', '2026-05-31')->rows()->firstWhere('itemId', $this->materialA->id);

        expect($may->opening)->toBe($april->closing)
            ->and($may->toArray())->toMatchArray(['receipts' => 500.0, 'losses' => 800.0, 'closing' => 1060.0]);
    });

    it('closes on the live stock balances when the period runs to today', function () {
        $rows = MassBalanceReport::between('2026-04-01', null)->rows();
        $live = $this->query->onHandByItem();

        $rows->each(fn (MassBalanceRow $row) => expect($row->closing)->toBe($live->get($row->itemId)->total()));
    });
});

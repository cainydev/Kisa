<?php

use App\Domain\Production\Actions\ReverseProductionBatch;
use App\Domain\Reporting\DTOs\MassBalanceRow;
use App\Domain\Reporting\Services\MassBalanceReport;
use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Actions\PostInventoryAdjustment;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Services\StockQuery;
use App\Filament\Pages\Mengenfluss;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/**
 * Two materials across two deliveries and two posted batches, all on the ledger:
 *
 *   2026-01-10  delivery 1: Material A container A 1000 g, Material B container M 1000 g
 *   2026-02-01  Blend A (50/50) 4 × 100 g: 200 g from A, 200 g from M
 *   2026-03-15  delivery 2: Material A container B 500 g, Material A container C 2000 g
 *   2026-04-01  Product A 1 × 100 g from B, then B is discarded (400 g lost that day)
 */
beforeEach(function () {
    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');

    [$this->containerA, $this->containerM] = receivedOn('2026-01-10', [
        [$this->materialA, 'A-1', 1000],
        [$this->materialB, 'M-1', 1000],
    ])->all();
    [$this->containerB] = receivedOn('2026-03-15', [
        [$this->materialA, 'B-1', 500],
        [$this->materialA, 'C-1', 2000],
    ])->all();

    $blend = publishedProduct('Blend A', [$this->materialA->id => 50, $this->materialB->id => 50]);
    postedBatch('2026-02-01', $blend, [$blend->variants->first()->id => 4], [$this->containerA->id => 200, $this->containerM->id => 200]);

    $single = publishedProduct('Product A', [$this->materialA->id => 100]);
    postedBatch('2026-04-01', $single, [$single->variants->first()->id => 1], [$this->containerB->id => 100]);

    app(CloseEmptyContainer::class)->execute($this->containerB, StockMovementReason::Discard, CarbonImmutable::parse('2026-04-01 16:00'));
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * @return array<string, mixed>|null
 */
function balanceRow(MassBalanceReport $report, string $material): ?array
{
    return $report->rows()->first(fn (MassBalanceRow $row): bool => $row->name === $material)?->toArray();
}

describe('lifetime balance', function () {
    it('reconciles receipts against consumption, losses and closing stock per material', function () {
        $rows = MassBalanceReport::between(null, null)->rows();

        expect($rows->pluck('name')->all())->toBe(['Material A', 'Material B'])
            ->and($rows->first()->toArray())->toBe([
                'item_id' => $this->materialA->id,
                'item' => 'Material A',
                'opening' => 0.0,
                'receipts' => 3500.0,
                'consumption' => 300.0,
                'losses' => 400.0,
                'adjustments' => 0.0,
                'closing' => 2800.0,
                'shortfall' => 0.0,
                'plausible' => true,
                'anomalies' => [],
            ])
            ->and($rows->last()->toArray())->toMatchArray([
                'receipts' => 1000.0,
                'consumption' => 200.0,
                'losses' => 0.0,
                'closing' => 800.0,
                'plausible' => true,
            ]);
    });

    it('closes on the live stock balances', function () {
        $closing = MassBalanceReport::between(null, null)->rows()->mapWithKeys(fn (MassBalanceRow $row): array => [$row->itemId => $row->closing]);

        expect($closing->all())->toBe(app(StockQuery::class)->onHandByItem()->map->total()->all());
    });

    it('sums the rows into totals', function () {
        expect(MassBalanceReport::between(null, null)->totals())->toBe([
            'items' => 2,
            'opening' => 0.0,
            'receipts' => 4500.0,
            'consumption' => 500.0,
            'losses' => 400.0,
            'adjustments' => 0.0,
            'closing' => 3600.0,
            'implausible' => 0,
        ]);
    });
});

describe('period', function () {
    it('dates receipts by delivery and consumption by run date', function () {
        $report = MassBalanceReport::between('2026-01-01', '2026-02-28');

        expect(balanceRow($report, 'Material A'))->toMatchArray([
            'opening' => 0.0,
            'receipts' => 1000.0,
            'consumption' => 200.0,
            'losses' => 0.0,
            'closing' => 800.0,
        ])->and(balanceRow($report, 'Material B'))->toMatchArray([
            'receipts' => 1000.0,
            'consumption' => 200.0,
            'closing' => 800.0,
        ]);
    });

    it('carries the stock before the period in as opening balance and dates losses inside it', function () {
        $report = MassBalanceReport::between('2026-03-01', '2026-12-31');

        expect(balanceRow($report, 'Material A'))->toMatchArray([
            'opening' => 800.0,
            'receipts' => 2500.0,
            'consumption' => 100.0,
            'losses' => 400.0,
            'closing' => 2800.0,
            'plausible' => true,
        ])->and(balanceRow($report, 'Material B'))->toMatchArray([
            'opening' => 800.0,
            'receipts' => 0.0,
            'consumption' => 0.0,
            'closing' => 800.0,
        ]);
    });

    it('keeps a period without receipts plausible when the opening stock covers it', function () {
        // February: no deliveries, but the blend draws from stock received in January.
        $report = MassBalanceReport::between('2026-02-01', '2026-02-28');

        expect(balanceRow($report, 'Material A'))->toMatchArray([
            'opening' => 1000.0,
            'receipts' => 0.0,
            'consumption' => 200.0,
            'losses' => 0.0,
            'closing' => 800.0,
            'plausible' => true,
        ])->and($report->totals()['implausible'])->toBe(0);
    });

    it('drops materials with neither stock nor movement up to the period end', function () {
        expect(MassBalanceReport::between('2025-01-01', '2025-12-31')->rows())->toBeEmpty();
    });
});

describe('plausibility', function () {
    it('tolerates half a gram of corrections', function () {
        app(PostInventoryAdjustment::class)->execute($this->containerA, '0.4', occurredAt: CarbonImmutable::parse('2026-05-01'));

        expect(balanceRow(MassBalanceReport::between(null, null), 'Material A'))->toMatchArray([
            'adjustments' => 0.4,
            'closing' => 2800.4,
            'plausible' => true,
        ]);
    });

    it('flags stock that appeared through corrections alone', function () {
        app(PostInventoryAdjustment::class)->execute($this->containerA, 50, occurredAt: CarbonImmutable::parse('2026-05-01'));

        $row = balanceRow(MassBalanceReport::between(null, null), 'Material A');

        expect($row)->toMatchArray(['adjustments' => 50.0, 'closing' => 2850.0, 'plausible' => false])
            ->and($row['anomalies'])->toBe(['Mehrmenge durch Korrektur ohne Wareneingang']);
    });

    it('flags consumption beyond what was justified in the period', function () {
        // Found 300 g more of B in May, then drew it all in June: within June
        // nothing justifies the draw beyond the opening stock.
        app(PostInventoryAdjustment::class)->execute($this->containerM, 300, occurredAt: CarbonImmutable::parse('2026-06-01'));
        $product = publishedProduct('Product B', [$this->materialB->id => 100], [1000]);
        postedBatch('2026-06-02', $product, [$product->variants->first()->id => 1], [$this->containerM->id => 1100]);

        $row = balanceRow(MassBalanceReport::between('2026-06-02', '2026-06-30'), 'Material B');

        expect($row)->toMatchArray(['opening' => 1100.0, 'consumption' => 1100.0, 'closing' => 0.0, 'plausible' => true])
            ->and(balanceRow(MassBalanceReport::between('2026-06-01', '2026-06-30'), 'Material B'))
            ->toMatchArray(['opening' => 800.0, 'adjustments' => 300.0, 'plausible' => false]);
    });

    it('counts a reversed batch back out of consumption', function () {
        $product = publishedProduct('Product C', [$this->materialA->id => 100]);
        $batch = postedBatch('2026-07-01', $product, [$product->variants->first()->id => 1], [$this->containerA->id => 100]);
        app(ReverseProductionBatch::class)->execute($batch, allowSyncedOutputs: true);

        expect(balanceRow(MassBalanceReport::between(null, null), 'Material A'))->toMatchArray([
            'consumption' => 300.0,
            'closing' => 2800.0,
        ]);
    });
});

describe('Mengenfluss page', function () {
    beforeEach(function () {
        $this->actingAs(operatorUser());
    });

    it('shows opening, receipts, consumption, losses, corrections and closing per material', function () {
        Livewire::withQueryParams(['dateFrom' => '2026-03-01', 'dateTo' => '2026-12-31'])
            ->test(Mengenfluss::class)
            ->assertOk()
            ->assertSee('Anfangsbestand')
            ->assertSee('Zugänge')
            ->assertSee('Verluste')
            ->assertSee('Korrekturen')
            ->assertSee('Endbestand')
            ->assertSee('Material A')
            ->assertSee('2.8 kg');
    });

    it('filters to flagged materials', function () {
        app(PostInventoryAdjustment::class)->execute($this->containerA, 50, occurredAt: CarbonImmutable::parse('2026-05-01'));

        Livewire::test(Mengenfluss::class)
            ->assertSee('1 Rohstoff mit Mengendifferenz')
            ->call('toggleIssues')
            ->assertSee('Material A')
            ->assertDontSee('Material B');
    });
});

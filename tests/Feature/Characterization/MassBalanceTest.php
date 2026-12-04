<?php

use App\Support\Stats\MassBalance;

/**
 * Two herbs across two deliveries and two bottlings:
 *
 *   2026-01-10  delivery 1: Material A bag A 1000 g, Material B bag M 1000 g
 *   2026-02-01  Blend A (50/50) 4 × 100 g: 200 g from A, 200 g from M
 *   2026-03-15  delivery 2: Material A bag B 500 g, Material A bag C 2000 g
 *   2026-04-01  Product A 1 × 100 g from B, then B is discarded (400 g)
 */
beforeEach(function () {
    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');

    $january = deliveryOn('2026-01-10');
    $march = deliveryOn('2026-03-15');

    $bagA = containerOf($this->materialA, 1000, ['delivery_id' => $january->id]);
    $bagM = containerOf($this->materialB, 1000, ['delivery_id' => $january->id]);
    $bagB = containerOf($this->materialA, 500, ['delivery_id' => $march->id]);
    containerOf($this->materialA, 2000, ['delivery_id' => $march->id]);

    $blend = productVariant('Blend A', [$this->materialA->id => 50, $this->materialB->id => 50]);
    bottleFrom($blend, 4, '2026-02-01', [$bagA, $bagM]);

    $single = productVariant('Product A', [$this->materialA->id => 100]);
    bottleFrom($single, 1, '2026-04-01', [$bagB]);

    $bagB->fresh()->discard();
});

/**
 * @return array<string, mixed>
 */
function balanceRow(MassBalance $balance, string $herb): ?array
{
    return $balance->rows()->firstWhere('herb', $herb);
}

describe('lifetime balance', function () {
    it('reconciles deliveries against usage, waste and stock per herb', function () {
        $rows = MassBalance::between(null, null)->rows();

        expect($rows->pluck('herb')->all())->toBe(['Material A', 'Material B'])
            ->and($rows->first())->toBe([
                'herb_id' => $this->materialA->id,
                'herb' => 'Material A',
                'delivered' => 3500.0,
                'used' => 300.0,
                'trashed' => 400.0,
                'stock' => 2800.0,
                'balance' => 2800.0,
                'shortfall' => 0,
                'plausible' => true,
            ])
            ->and($rows->last())->toMatchArray([
                'delivered' => 1000.0,
                'used' => 200.0,
                'trashed' => 0.0,
                'stock' => 800.0,
                'balance' => 800.0,
                'plausible' => true,
            ]);
    });

    it('counts discarded bags as delivered so their waste is explained', function () {
        expect(balanceRow(MassBalance::between(null, null), 'Material A'))
            ->toMatchArray(['delivered' => 3500.0, 'trashed' => 400.0]);
    });

    it('sums the rows into totals', function () {
        $expected = [
            'herbs' => 2,
            'delivered' => 4500.0,
            'used' => 500.0,
            'trashed' => 400.0,
            'stock' => 3600.0,
            'implausible' => 0,
        ];

        $balance = MassBalance::between(null, null);

        expect($balance->totals())->toBe($expected)
            ->and(MassBalance::totalsForRows($balance->rows()))->toBe($expected);
    });
});

describe('date window', function () {
    it('filters deliveries by delivery date and usage by bottling date', function () {
        $balance = MassBalance::between('2026-01-01', '2026-02-28');

        expect(balanceRow($balance, 'Material A'))->toMatchArray([
            'delivered' => 1000.0,
            'used' => 200.0,
            'trashed' => 400.0,
            'stock' => 2800.0,
            'balance' => 400.0,
        ])->and(balanceRow($balance, 'Material B'))->toMatchArray([
            'delivered' => 1000.0,
            'used' => 200.0,
            'balance' => 800.0,
        ]);
    });

    it('drops herbs with no inflow, usage or waste in the window', function () {
        $balance = MassBalance::between('2026-03-01', '2026-12-31');

        expect($balance->rows()->pluck('herb')->all())->toBe(['Material A'])
            ->and(balanceRow($balance, 'Material A'))->toMatchArray([
                'delivered' => 2500.0,
                'used' => 100.0,
                'trashed' => 400.0,
                'balance' => 2000.0,
            ]);
    });

    it('applies lifetime waste to every window, which can flag a shortfall', function () {
        // February has no deliveries but the blend bottling; Material A's 400 g of
        // lifetime waste lands here too.
        $balance = MassBalance::between('2026-02-01', '2026-02-28');

        expect(balanceRow($balance, 'Material A'))->toMatchArray([
            'delivered' => 0.0,
            'used' => 200.0,
            'trashed' => 400.0,
            'balance' => -600.0,
            'shortfall' => 600.0,
            'plausible' => false,
        ])->and(balanceRow($balance, 'Material B'))->toMatchArray([
            'balance' => -200.0,
            'plausible' => false,
        ])->and($balance->totals()['implausible'])->toBe(2);
    });
});

describe('plausibility', function () {
    beforeEach(function () {
        $this->materialC = materialNamed('Material C');
        $this->productC = productVariant('Product C', [$this->materialC->id => 100]);
    });

    it('tolerates up to half a gram of rounding noise', function () {
        $bag = containerOf($this->materialC, 1000, ['delivery_id' => deliveryOn('2026-05-01')->id]);
        bottleFrom($this->productC, 1, '2026-05-02', [$bag], [$bag->id => 1000.4]);

        expect(balanceRow(MassBalance::between(null, null), 'Material C'))->toMatchArray([
            'balance' => -0.4,
            'shortfall' => 0.4,
            'plausible' => true,
            'stock' => 0.0,
        ]);
    });

    it('flags more than half a gram over the input', function () {
        $bag = containerOf($this->materialC, 1000, ['delivery_id' => deliveryOn('2026-05-01')->id]);
        bottleFrom($this->productC, 1, '2026-05-02', [$bag], [$bag->id => 1000.6]);

        expect(balanceRow(MassBalance::between(null, null), 'Material C'))->toMatchArray([
            'balance' => -0.6,
            'shortfall' => 0.6,
            'plausible' => false,
        ]);
    });
});

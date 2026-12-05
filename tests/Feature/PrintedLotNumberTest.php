<?php

use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Models\StockContainer;
use App\Models\Bottle;
use App\Models\Product;

/**
 * Printed lot numbers of posted batches: a blend gets a generated number
 * from the run date plus a day sequence; a single-lot batch keeps the
 * supplier's lot number.
 */
beforeEach(function () {
    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');
    $this->blend = publishedProduct('Blend A', [$this->materialA->id => 50, $this->materialB->id => 50]);
    $this->containerA = stockedContainer($this->materialA, 'A-1', 5000);
    $this->containerB = stockedContainer($this->materialB, 'B-1', 5000);
    $this->run = productionRun('2026-07-24');
});

/**
 * Post a 1 × 100 g blend batch in the given run and return its printed number.
 */
function blendLotNumber(?Bottle $run = null): string
{
    return postedBatch(
        '2026-07-24',
        test()->blend,
        [test()->blend->variants->first()->id => 1],
        [test()->containerA->id => 50, test()->containerB->id => 50],
        $run ?? test()->run,
    )->printed_lot_number;
}

describe('generated lot numbers', function () {
    it('builds the number from the run date plus a sequence', function () {
        expect(blendLotNumber())->toBe('2607241');
    });

    it('increments the sequence so numbers do not collide within a day', function () {
        $numbers = [blendLotNumber(), blendLotNumber(), blendLotNumber(productionRun('2026-07-24'))];

        expect($numbers)->toBe(['2607241', '2607242', '2607243'])
            ->and(ProductionBatch::query()->pluck('generated_lot_number')->all())->toBe($numbers);
    });

    it('keeps the number a string rather than a coerced integer', function () {
        expect(blendLotNumber())->toBeString()->toStartWith('260724');
    });

    it('starts a new sequence on another day', function () {
        blendLotNumber();

        expect(blendLotNumber(productionRun('2026-07-25')))->toBe('2607251');
    });
});

describe('passed-through lot numbers', function () {
    it('keeps the supplier lot number of a single-lot batch', function () {
        $single = publishedProduct('Product A', [$this->materialA->id => 100]);

        $batch = postedBatch('2026-07-24', $single, [$single->variants->first()->id => 1], [$this->containerA->id => 100], $this->run);

        expect($batch->printed_lot_number)->toBe('A-1')
            ->and($batch->is_generated_lot_number)->toBeFalse()
            ->and($batch->provenance_lot_id)->toBe($this->containerA->lot_id);
    });

    it('generates a number for a single material drawn from two lots', function () {
        $single = publishedProduct('Product A', [$this->materialA->id => 100]);
        $second = stockedContainer($this->materialA, 'A-2', 5000);

        $batch = postedBatch('2026-07-24', $single, [$single->variants->first()->id => 1], [$this->containerA->id => 50, $second->id => 50], $this->run);

        expect($batch->is_generated_lot_number)->toBeTrue()
            ->and($batch->printed_lot_number)->toBe('2607241');
    });
});

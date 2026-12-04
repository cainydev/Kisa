<?php

use App\Filament\Resources\Bags\Pages\EditBag;
use App\Filament\Resources\Bags\Pages\ListBags;
use App\Models\Bag;
use App\Support\Stats\HerbStock;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->herb = materialNamed('Material A');
    $this->variant = productVariant('Product A', [$this->herb->id => 100]);
});

/**
 * Draw the given grams from the bag, one bottling per draw.
 */
function drawFromBag(Bag $bag, float ...$grams): Bag
{
    foreach ($grams as $amount) {
        bottleFrom(test()->variant, 1, '2026-06-01', [$bag], [$bag->id => $amount]);
    }

    return $bag->fresh();
}

describe('bag balance', function () {
    it('subtracts every ingredient draw from the bag size', function () {
        $bag = drawFromBag(containerOf($this->herb, 1000), 125.5, 200, 74.25);

        expect($bag->getCurrent())->toBe(600.25)
            ->and($bag->getCurrentWithTrashed())->toBe(600.25);
    });

    it('also subtracts the trashed grams in the with-trashed balance', function () {
        $bag = drawFromBag(containerOf($this->herb, 1000, ['trashed' => 50]), 125.5);

        expect($bag->getCurrent())->toBe(874.5)
            ->and($bag->getCurrentWithTrashed())->toBe(824.5);
    });

    it('goes negative when a bag is overdrawn', function () {
        $bag = drawFromBag(containerOf($this->herb, 500), 400, 150);

        expect($bag->getCurrent())->toBe(-50.0);
    });
});

describe('discarding a bag', function () {
    it('books the floored remainder as trashed and soft-deletes the bag', function () {
        $bag = drawFromBag(containerOf($this->herb, 1000), 300);

        expect($bag->discard())->toBeTrue();

        $bag = Bag::withTrashed()->find($bag->id);
        expect($bag->trashed())->toBeTrue()
            ->and($bag->trashed)->toBe(700)
            ->and($bag->getCurrentWithTrashed())->toBe(0.0);
    });

    it('floors a half-gram remainder instead of rounding the bag negative', function () {
        $bag = drawFromBag(containerOf($this->herb, 1000), 125.5);

        $bag->discard();

        $bag = Bag::withTrashed()->find($bag->id);
        expect($bag->trashed)->toBe(874)
            ->and($bag->getCurrentWithTrashed())->toBe(0.5);
    });

    it('records zero waste for an overdrawn bag instead of a negative amount', function () {
        $bag = drawFromBag(containerOf($this->herb, 500), 550);

        $bag->discard();

        $bag = Bag::withTrashed()->find($bag->id);
        expect($bag->trashed())->toBeTrue()
            ->and($bag->trashed)->toBe(0)
            ->and($bag->getCurrentWithTrashed())->toBe(-50.0);
    });

    it('overwrites an earlier partial waste booking with the full remainder', function () {
        $bag = drawFromBag(containerOf($this->herb, 1000, ['trashed' => 100]), 200);

        $bag->discard();

        expect(Bag::withTrashed()->find($bag->id)->trashed)->toBe(800);
    });
});

describe('herb stock', function () {
    it('sums the bags with-trashed balances', function () {
        $bags = collect([
            drawFromBag(containerOf($this->herb, 1000), 125.55),
            containerOf($this->herb, 500, ['trashed' => 100]),
        ]);

        // 874.45 + 400 = 1274.45, rounded to one decimal.
        expect(HerbStock::forBags($bags))->toBe(1274.5);
    });

    it('clamps an overdrawn herb to zero', function () {
        $bags = collect([
            drawFromBag(containerOf($this->herb, 500), 600),
            containerOf($this->herb, 50),
        ]);

        expect(HerbStock::forBags($bags))->toBe(0.0);
    });

    it('treats an empty bag list as no stock', function () {
        expect(HerbStock::forBags(collect()))->toBe(0.0);
    });

    it('derives stock from aggregates the same way', function () {
        expect(HerbStock::fromAggregates(1000, 125.55, 0))->toBe(874.5)
            ->and(HerbStock::fromAggregates(1000, 900, 200))->toBe(0.0)
            ->and(HerbStock::fromAggregates(0, 0, 0))->toBe(0.0);
    });
});

describe('Entsorgen in the bag table', function () {
    beforeEach(function () {
        $this->actingAs(operatorUser());
    });

    it('discards the bag instead of a raw delete', function () {
        $bag = drawFromBag(containerOf($this->herb, 1000), 250);

        Livewire::test(ListBags::class)
            ->callAction(TestAction::make('delete')->table($bag))
            ->assertNotified('Gebinde entsorgt');

        $bag = Bag::withTrashed()->find($bag->id);
        expect($bag->trashed())->toBeTrue()
            ->and($bag->trashed)->toBe(750)
            ->and($bag->getCurrentWithTrashed())->toBe(0.0);
    });

    it('discards the bag from the edit page header', function () {
        $bag = drawFromBag(containerOf($this->herb, 1000), 125.5);

        Livewire::test(EditBag::class, ['record' => $bag->id])
            ->callAction('delete')
            ->assertNotified('Gebinde entsorgt');

        $bag = Bag::withTrashed()->find($bag->id);
        expect($bag->trashed())->toBeTrue()
            ->and($bag->trashed)->toBe(874)
            ->and($bag->getCurrentWithTrashed())->toBe(0.5);
    });

    it('discards every selected bag in bulk', function () {
        $first = drawFromBag(containerOf($this->herb, 1000), 400);
        $second = containerOf($this->herb, 500);

        Livewire::test(ListBags::class)
            ->selectTableRecords([$first->id, $second->id])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $first = Bag::withTrashed()->find($first->id);
        $second = Bag::withTrashed()->find($second->id);

        expect($first->trashed())->toBeTrue()
            ->and($first->trashed)->toBe(600)
            ->and($second->trashed())->toBeTrue()
            ->and($second->trashed)->toBe(500);
    });
});

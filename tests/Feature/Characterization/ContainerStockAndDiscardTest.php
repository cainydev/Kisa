<?php

use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Services\StockQuery;
use App\Filament\Resources\Containers\Pages\EditContainer;
use App\Filament\Resources\Containers\Pages\ListContainers;
use App\Domain\Stock\Models\StockContainer;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->material = materialNamed('Material A');
    $this->product = publishedProduct('Product A', [$this->material->id => 100]);
});

afterEach(function () {
    expectLedgerReconciles();
});

/**
 * Draw the given grams from the container, one posted batch per draw.
 */
function drawFrom(StockContainer $container, float ...$grams): StockContainer
{
    foreach ($grams as $amount) {
        postedBatch('2026-06-01', test()->product, [test()->product->variants->first()->id => 1], [$container->id => $amount]);
    }

    return $container->fresh();
}

function containerWith(int $grams, string $charge = 'A-1'): StockContainer
{
    return receivedOn('2026-05-01', [[test()->material, $charge, $grams]])->first();
}

/**
 * @return array{total: float, trashed: float, used: float, free: float}
 */
function breakdownOf(StockContainer $container): array
{
    return app(StockQuery::class)->containerBreakdown([$container->id])->first()->toArray();
}

describe('container balance', function () {
    it('subtracts every production draw from the received quantity', function () {
        $container = drawFrom(containerWith(1000), 125.5, 200, 74.25);

        expect(breakdownOf($container))->toBe(['total' => 1000.0, 'trashed' => 0.0, 'used' => 399.75, 'free' => 600.25]);
    });

    it('counts booked losses as trashed, not as used', function () {
        $container = containerWith(1000);
        app(RecordStockLoss::class)->execute($container, 50, StockMovementReason::Spillage);
        drawFrom($container, 125.5);

        expect(breakdownOf($container))->toBe(['total' => 1000.0, 'trashed' => 50.0, 'used' => 125.5, 'free' => 824.5]);
    });

    it('never lets a container be overdrawn', function () {
        $container = containerWith(500);

        expect(fn () => drawFrom($container, 550))->toThrow(DomainException::class);
        expect(breakdownOf($container)['free'])->toBe(500.0);
    });
});

describe('closing a container', function () {
    it('books the exact remainder as lost and closes the container', function () {
        $container = drawFrom(containerWith(1000), 125.5);

        app(CloseEmptyContainer::class)->execute($container);

        expect(StockContainer::query()->find($container->id)->isOpen())->toBeFalse()
            ->and(breakdownOf($container))->toBe(['total' => 1000.0, 'trashed' => 874.5, 'used' => 125.5, 'free' => 0.0]);
    });

    it('adds the remainder to earlier partial losses', function () {
        $container = drawFrom(containerWith(1000), 200);
        app(RecordStockLoss::class)->execute($container, 100, StockMovementReason::Sample);

        app(CloseEmptyContainer::class)->execute($container);

        expect(breakdownOf($container))->toBe(['total' => 1000.0, 'trashed' => 800.0, 'used' => 200.0, 'free' => 0.0]);
    });

    it('does nothing for a container that is already closed', function () {
        $container = containerWith(500);
        app(CloseEmptyContainer::class)->execute($container);

        expect(app(CloseEmptyContainer::class)->execute($container))->toBeNull()
            ->and(breakdownOf($container)['trashed'])->toBe(500.0);
    });
});

describe('material stock', function () {
    it('sums its containers from the ledger', function () {
        drawFrom(containerWith(1000), 125.55);
        $second = containerWith(500, 'A-2');
        app(RecordStockLoss::class)->execute($second, 100, StockMovementReason::Moisture);

        expect(app(StockQuery::class)->onHandByItem([$this->material->id])->first()->total())->toBe(1274.45);
    });

    it('keeps quarantined stock apart from usable stock', function () {
        containerWith(1000);
        receivedOn('2026-05-02', [[$this->material, 'Q-1', 300]], inspection: ['approved' => false]);

        $stock = app(StockQuery::class)->onHandByItem([$this->material->id])->first();

        expect($stock->unrestricted)->toBe(1000.0)
            ->and($stock->quarantined)->toBe(300.0)
            ->and($stock->total())->toBe(1300.0);
    });

    it('reports a material without containers as no stock', function () {
        expect(app(StockQuery::class)->onHandByItem([$this->material->id])->first()->total())->toBe(0.0);
    });
});

describe('Entsorgen in the container table', function () {
    beforeEach(function () {
        $this->actingAs(operatorUser());
    });

    it('closes the container through the ledger instead of a raw delete', function () {
        $container = drawFrom(containerWith(1000), 250);

        Livewire::test(ListContainers::class)
            ->callAction(TestAction::make('discard')->table($container))
            ->assertNotified('Gebinde entsorgt');

        expect(StockContainer::query()->find($container->id)->isOpen())->toBeFalse()
            ->and(breakdownOf($container))->toBe(['total' => 1000.0, 'trashed' => 750.0, 'used' => 250.0, 'free' => 0.0]);
    });

    it('closes the container from the edit page header', function () {
        $container = drawFrom(containerWith(1000), 125.5);

        Livewire::test(EditContainer::class, ['record' => $container->id])
            ->callAction('discard')
            ->assertNotified('Gebinde entsorgt');

        expect(breakdownOf($container))->toBe(['total' => 1000.0, 'trashed' => 874.5, 'used' => 125.5, 'free' => 0.0]);
    });

    it('closes every selected container in bulk', function () {
        $first = drawFrom(containerWith(1000), 400);
        $second = containerWith(500, 'A-2');

        Livewire::test(ListContainers::class)
            ->selectTableRecords([$first->id, $second->id])
            ->callAction(TestAction::make('discard')->table()->bulk());

        expect(breakdownOf($first)['trashed'])->toBe(600.0)
            ->and(breakdownOf($second)['trashed'])->toBe(500.0);
    });

    it('shows the live remaining stock in the table', function () {
        $container = drawFrom(containerWith(1000), 250);

        Livewire::test(ListContainers::class)->assertSee('750g');
    });
});

<?php

use App\Domain\Reporting\Models\ItemForecast;
use App\Filament\Widgets\Reorder;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\ItemsToReorderTool;
use App\Domain\Catalog\Models\Item;
use App\Models\Variant;
use App\Services\Stats\OpenOrderReservations;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(operatorUser());

    CarbonImmutable::setTestNow('2026-11-12 10:00:00');
});

/**
 * A material with the given live stock in the warehouse and a stored usage
 * rate per day.
 */
function materialWithStock(string $name, float $stock, float $dailyUsage = 10): Item
{
    $material = materialNamed($name);
    receivedOn('2026-11-01', [[$material, "{$name}-1", (int) $stock]]);
    forecastFor($material->id, $dailyUsage);

    return $material;
}

/**
 * A variant of a product with a published recipe (material id => %), at the
 * given Billbee stock. Negative stock = sold but not yet produced.
 *
 * @param  array<int, float>  $recipe
 */
function soldVariant(string $name, array $recipe, int $size, int $stock): Variant
{
    $variant = publishedProduct($name, $recipe, [$size])->variants->first();
    $variant->updateQuietly(['stock' => $stock]);

    return $variant;
}

describe('open order reservations', function () {
    it('reserves the materials of sold but not yet produced units', function () {
        $materialA = materialWithStock('Material A', 5000);
        $materialB = materialWithStock('Material B', 5000);
        soldVariant('Blend A', [$materialA->id => 60, $materialB->id => 40], size: 100, stock: -10);

        $reservations = app(OpenOrderReservations::class)->perItem();

        expect($reservations->get($materialA->id)->grams)->toBe(600.0)
            ->and($reservations->get($materialB->id)->grams)->toBe(400.0)
            ->and($reservations->get($materialA->id)->lines)->toBe([
                ['variant' => 'Blend A 100g', 'missing' => 10, 'grams' => 600.0],
            ]);
    });

    it('adds up reservations across products', function () {
        $materialA = materialWithStock('Material A', 5000);
        soldVariant('Product A', [$materialA->id => 100], size: 50, stock: -4);
        soldVariant('Blend A', [$materialA->id => 50, materialNamed('Material B')->id => 50], size: 100, stock: -2);

        expect(app(OpenOrderReservations::class)->perItem()->get($materialA->id)->grams)->toBe(300.0);
    });

    it('ignores products that are still in stock', function () {
        $materialA = materialWithStock('Material A', 5000);
        soldVariant('Product A', [$materialA->id => 100], size: 50, stock: 0);
        soldVariant('Blend A', [$materialA->id => 100], size: 50, stock: 12);

        expect(app(OpenOrderReservations::class)->perItem())->toBeEmpty();
    });
});

describe('depletion with reservations', function () {
    it('projects the live stock at the forecast rate when nothing is reserved', function () {
        $forecast = forecastFor(materialNamed('Material A')->id, 10);

        expect($forecast->depletionDateFor(1000)->toDateString())->toBe('2027-02-20');
    });

    it('pulls the date forward by the reserved grams', function () {
        $forecast = forecastFor(materialNamed('Material A')->id, 10);

        expect($forecast->depletionDateFor(1000, 400)->toDateString())->toBe('2027-01-11');
    });

    it('is today when the reservation exceeds the stock', function () {
        $forecast = forecastFor(materialNamed('Material A')->id, 10);

        expect($forecast->depletionDateFor(1000, 1200)->isToday())->toBeTrue();
    });

    it('never runs out without usage', function () {
        expect(ItemForecast::depletion(1000, 0))->toBeNull()
            ->and(forecastFor(materialNamed('Material A')->id, 0)->depletionDateFor(1000))->toBeNull();
    });
});

describe('reorder table', function () {
    it('shows the reservation and flags materials that cannot cover their orders', function () {
        $materialA = materialWithStock('Material A', 1000);
        soldVariant('Product A', [$materialA->id => 100], size: 100, stock: -12);

        Livewire::test(Reorder::class)
            ->assertSee('1,200.0 g')
            ->assertSee('200.0 g fehlen')
            ->assertSee('Reicht nicht');
    });

    it('sorts materials short for orders to the top', function () {
        materialWithStock('Ruhig', 1000, dailyUsage: 1);
        $knapp = materialWithStock('Knapp', 5000, dailyUsage: 1);
        soldVariant('Großbestellung', [$knapp->id => 100], size: 1000, stock: -6);

        Livewire::test(Reorder::class)
            ->assertSeeInOrder(['Knapp', 'Ruhig']);
    });

    it('ranks the bigger shortfall first among materials that cannot cover their orders', function () {
        $wenig = materialWithStock('Wenig', 1000);
        $viel = materialWithStock('Viel', 1000);
        soldVariant('Kleine Bestellung', [$wenig->id => 100], size: 100, stock: -11);
        soldVariant('Große Bestellung', [$viel->id => 100], size: 100, stock: -50);

        Livewire::test(Reorder::class)
            ->assertSeeInOrder(['Viel', 'Wenig']);
    });

    it('leaves materials without open orders unchanged', function () {
        materialWithStock('Material A', 1000);

        Livewire::test(Reorder::class)
            ->assertDontSee('Reicht nicht')
            ->assertDontSee('fehlen');
    });
});

describe('materials-to-reorder tool', function () {
    it('includes materials that only run out because of open orders', function () {
        $materialA = materialWithStock('Material A', 5000, dailyUsage: 1);
        soldVariant('Product A', [$materialA->id => 100], size: 1000, stock: -6);

        KisServer::tool(ItemsToReorderTool::class, ['within_days' => 30])
            ->assertOk()
            ->assertSee('Material A')
            ->assertSee('für offene, noch nicht abgefüllte Bestellungen reserviert');
    });
});

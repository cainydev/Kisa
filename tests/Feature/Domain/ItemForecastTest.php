<?php

use App\Domain\Production\Actions\ReverseProductionBatch;
use App\Domain\Reporting\Models\ItemForecast;
use App\Domain\Reporting\Services\ItemForecastService;
use App\Domain\Reporting\Services\VariantForecastService;
use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Filament\Widgets\Reorder;
use App\Jobs\RefreshItemForecasts;
use App\Models\Order;
use App\Services\Stats\DepletionForecast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-06-30 12:00:00');

    $this->material = materialNamed('Material A');
    $this->product = publishedProduct('Product A', [$this->material->id => 100], [100]);
    $this->variant = $this->product->variants->first();

    $this->container = receivedOn('2026-04-01', [[$this->material, 'A-1', 5000]])->first();
    postedBatch('2026-05-01', $this->product, [$this->variant->id => 3], [$this->container->id => 300]);
    postedBatch('2026-06-15', $this->product, [$this->variant->id => 6], [$this->container->id => 600]);
    app(RecordStockLoss::class)->execute($this->container, 100, StockMovementReason::Spillage, CarbonImmutable::parse('2026-06-20'));
});

function forecastOf(int $itemId): ItemForecast
{
    return ItemForecast::query()->where('item_id', $itemId)->sole();
}

describe('raw-material forecasts', function () {
    it('builds the usage and stock history from the ledger', function () {
        app(ItemForecastService::class)->generate();

        $forecast = forecastOf($this->material->id);

        expect($forecast->window_start->toDateString())->toBe('2026-04-01')
            ->and($forecast->window_end->toDateString())->toBe('2026-06-30')
            ->and($forecast->usage_series)->toBe(['2026-05-01' => 300, '2026-06-15' => 600, '2026-06-20' => 100])
            ->and($forecast->stock_series)->toBe([
                '2026-04-01' => 5000,
                '2026-05-01' => 4700,
                '2026-06-15' => 4100,
                '2026-06-20' => 4000,
            ])
            ->and($forecast->total_usage)->toBe(1000.0);
    });

    it('rates usage over the recent window and projects the depletion date from live stock', function () {
        app(ItemForecastService::class)->generate();

        $forecast = forecastOf($this->material->id);

        // 91 days in the window; the 90-day recent window holds all usage:
        // 4000 g left at 1000/90 g a day lasts 360 days.
        expect(round($forecast->avg_daily_usage, 4))->toBe(round(1000 / 91, 4))
            ->and(round($forecast->forecast_daily_usage, 4))->toBe(round(1000 / 90, 4))
            ->and($forecast->depletion_date->toDateString())->toBe('2027-06-25');
    });

    it('nets a reversed batch out of the usage', function () {
        $batch = postedBatch('2026-06-25', $this->product, [$this->variant->id => 1], [$this->container->id => 100]);
        app(ReverseProductionBatch::class)->execute($batch, allowSyncedOutputs: true);

        app(ItemForecastService::class)->generate();

        expect(forecastOf($this->material->id)->total_usage)->toBe(1000.0);
    });

    it('reads live stock after a new movement without regenerating', function () {
        app(ItemForecastService::class)->generate();
        $before = app(DepletionForecast::class)->materials(365)->first();

        app(RecordStockLoss::class)->execute($this->container, 2000, StockMovementReason::Expired);
        $after = app(DepletionForecast::class)->materials(365)->first();

        expect($before['stock'])->toBe(4000.0)
            ->and($after['stock'])->toBe(2000.0)
            ->and($after['depletion']->lt($before['depletion']))->toBeTrue()
            ->and(forecastOf($this->material->id)->generated_at->toDateTimeString())->toBe('2026-06-30 12:00:00');
    });
});

describe('finished-good forecasts', function () {
    beforeEach(function () {
        $this->variant->updateQuietly(['stock' => 12]);

        foreach (['2026-05-10' => 4, '2026-06-10' => 8] as $date => $quantity) {
            $order = Order::create([
                'billbee_id' => "BB-{$date}",
                'order_number' => "O-{$date}",
                'date' => $date,
                'paid_at' => $date,
                'shipped_at' => $date,
                'total' => 10,
                'currency' => 'EUR',
                'status' => 4,
            ]);
            $order->positions()->create(['variant_id' => $this->variant->id, 'billbee_id' => "P-{$date}", 'quantity' => $quantity, 'price' => 5, 'tax_percent' => 7]);
        }
    });

    it('keys sales forecasts by the variant item', function () {
        app(VariantForecastService::class)->generate();

        $forecast = forecastOf($this->variant->item_id);

        expect($forecast->usage_series)->toBe(['2026-05-10' => 4, '2026-06-10' => 8])
            ->and($forecast->total_usage)->toBe(12.0)
            ->and($forecast->stock_series['2026-06-30'])->toBe(12);
    });

    it('lists variants that run out within the horizon on their live stock', function () {
        app(VariantForecastService::class)->generate();

        expect(app(DepletionForecast::class)->variants(30))->toBeEmpty();

        $this->variant->updateQuietly(['stock' => 1]);

        expect(app(DepletionForecast::class)->variants(30)->pluck('variant.id')->all())->toBe([$this->variant->id]);
    });
});

describe('nightly command', function () {
    it('regenerates materials and variants', function () {
        expect(Artisan::call('stats:generate'))->toBe(0)
            ->and(ItemForecast::query()->pluck('item_id')->sort()->values()->all())
            ->toBe(collect([$this->material->id, $this->variant->item_id])->sort()->values()->all());
    });

    it('rejects an unknown entity', function () {
        expect(Artisan::call('stats:generate', ['entity' => 'nonsense']))->toBe(1);
    });
});

describe('reorder widget', function () {
    it('shows live stock beside the stored usage rates', function () {
        $this->actingAs(operatorUser());
        app(ItemForecastService::class)->generate();
        app(RecordStockLoss::class)->execute($this->container, 500, StockMovementReason::Sample);

        Livewire::test(Reorder::class)
            ->assertSee('Material A')
            ->assertSee('3,500.0 g');
    });
});

describe('event-driven item forecast refresh', function () {
    it('queues RefreshItemForecasts when stock documents are posted or reversed', function () {
        Queue::fake([RefreshItemForecasts::class]);

        $batch = postedBatch('2026-06-25', $this->product, [$this->variant->id => 1], [$this->container->id => 100]);

        Queue::assertPushed(RefreshItemForecasts::class, fn (RefreshItemForecasts $job): bool => $job->itemIds === [$this->material->id]);

        Queue::fake([RefreshItemForecasts::class]);

        app(ReverseProductionBatch::class)->execute($batch, allowSyncedOutputs: true);

        Queue::assertPushed(RefreshItemForecasts::class, fn (RefreshItemForecasts $job): bool => $job->itemIds === [$this->material->id]);
    });

    it('rebuilds only the targeted items when RefreshItemForecasts runs', function () {
        $other = materialNamed('Material B');
        receivedOn('2026-04-01', [[$other, 'B-1', 2000]]);

        (new RefreshItemForecasts([$this->material->id, $this->material->id]))->handle(app(ItemForecastService::class));

        expect(ItemForecast::query()->where('item_id', $this->material->id)->exists())->toBeTrue()
            ->and(forecastOf($this->material->id)->total_usage)->toBe(1000.0)
            ->and(ItemForecast::query()->where('item_id', $other->id)->exists())->toBeFalse();
    });
});

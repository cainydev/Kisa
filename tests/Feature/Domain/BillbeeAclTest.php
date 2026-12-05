<?php

use App\Http\Middleware\AuthenticateBillbeeRequest;
use App\Jobs\SyncVariantFromBillbee;
use App\Models\Order;
use App\Models\OrderPosition;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-05 10:00:00');

    $type = ProductType::create(['name' => 'Single', 'compound' => false]);
    $this->product = Product::create(['name' => 'Product A', 'product_type_id' => $type->id]);
});

function variantWith(array $attributes): Variant
{
    return Variant::create(['product_id' => test()->product->id, 'size' => 100, ...$attributes]);
}

describe('creating a variant', function () {
    it('fetches its Billbee data in the background instead of while saving', function () {
        $sent = fakeBillbee([]);

        $variant = variantWith(['sku' => 'SKU-A']);

        Queue::assertPushed(SyncVariantFromBillbee::class, fn (SyncVariantFromBillbee $job): bool => $job->variantId === $variant->id);
        expect($sent)->toHaveCount(0);
    });

    it('does not ask Billbee about a variant it cannot match', function () {
        variantWith([]);

        Queue::assertNotPushed(SyncVariantFromBillbee::class);
    });

    it('fills stock, ids and EAN from Billbee in the background job', function () {
        fakeBillbee(['GET products/' => billbeeProduct(42, 'SKU-A', 17, '4000000000024')]);
        $variant = variantWith(['sku' => 'SKU-A']);

        app()->call([new SyncVariantFromBillbee($variant->id), 'handle']);

        $variant->refresh();
        expect($variant->stock)->toBe(17)
            ->and($variant->billbee_id)->toEqual(42)
            ->and($variant->ean)->toBe('4000000000024')
            ->and($variant->stock_synced_at->toDateTimeString())->toBe('2026-12-05 10:00:00');
    });
});

describe('billbee webhook', function () {
    beforeEach(function () {
        $this->withoutMiddleware(AuthenticateBillbeeRequest::class);
        $this->variant = variantWith(['sku' => 'SKU-A', 'billbee_id' => 42, 'stock' => 5]);
    });

    it('rejects stock updates with bad parameters', function (array $parameters) {
        $this->post('/api/billbee?Action=SetStock', $parameters)->assertStatus(400);

        expect($this->variant->fresh()->stock)->toBe(5);
    })->with([
        'no product' => [['AvailableStock' => 3]],
        'empty product' => [['ProductId' => '', 'AvailableStock' => 3]],
        'no stock' => [['ProductId' => 42]],
        'stock not a number' => [['ProductId' => 42, 'AvailableStock' => 'viele']],
    ]);

    it('stores the new stock and when it was synced', function () {
        $this->post('/api/billbee?Action=SetStock', ['ProductId' => 42, 'AvailableStock' => '-2'])
            ->assertOk()
            ->assertSee('Stock updated');

        $variant = $this->variant->fresh();
        expect($variant->stock)->toBe(-2)
            ->and($variant->stock_synced_at->toDateTimeString())->toBe('2026-12-05 10:00:00');
    });

    it('finds a variant known only by SKU through Billbee', function () {
        fakeBillbee(['GET products/99' => billbeeProduct(99, 'SKU-B', 0)]);
        $other = variantWith(['sku' => 'SKU-B']);

        $this->post('/api/billbee?Action=SetStock', ['ProductId' => 99, 'AvailableStock' => 8])->assertOk();

        expect($other->fresh()->stock)->toBe(8);
    });

    it('reports an unknown product', function () {
        fakeBillbee([]);

        $this->post('/api/billbee?Action=SetStock', ['ProductId' => 12345, 'AvailableStock' => 8])->assertStatus(400);
    });

    it('rejects order states that are not a number', function () {
        Order::create(['billbee_id' => 'B-1', 'date' => now(), 'total' => 10, 'currency' => 'EUR', 'status' => 1]);

        $this->post('/api/billbee?Action=SetOrderState', ['OrderId' => 'B-1', 'NewStateId' => 'versendet'])->assertStatus(400);
        $this->post('/api/billbee?Action=SetOrderState', ['NewStateId' => 4])->assertStatus(400);

        expect(Order::sole()->status)->toBe(1);
    });

    it('updates an order state', function () {
        Order::create(['billbee_id' => 'B-1', 'date' => now(), 'total' => 10, 'currency' => 'EUR', 'status' => 1]);

        $this->post('/api/billbee?Action=SetOrderState', ['OrderId' => 'B-1', 'NewStateId' => '4'])->assertOk();

        expect(Order::sole()->status)->toBe(4);
    });

    it('describes a product and rejects an empty id', function () {
        $this->get('/api/billbee?Action=GetProduct&ProductId=')->assertStatus(400);

        $this->get('/api/billbee?Action=GetProduct&ProductId=SKU-A')
            ->assertOk()
            ->assertJson(['sku' => 'SKU-A', 'quantity' => 5]);
    });
});

describe('fetch commands', function () {
    it('stamps the sync time on every product sync', function () {
        $variant = variantWith(['sku' => 'SKU-A', 'stock' => 1]);
        fakeBillbee(['GET products' => [
            'Paging' => ['Page' => 1, 'TotalPages' => 1, 'TotalRows' => 1, 'PageSize' => 100],
            'Data' => [['Id' => 42, 'SKU' => 'SKU-A', 'EAN' => '4000000000024', 'StockCurrent' => 12]],
        ]]);

        $this->artisan('billbee:products')->assertSuccessful();

        $variant->refresh();
        expect($variant->stock)->toBe(12)
            ->and($variant->ean)->toBe('4000000000024')
            ->and($variant->stock_synced_at->toDateTimeString())->toBe('2026-12-05 10:00:00');
    });

    it('stores order money exactly and refreshes the ordered variants', function () {
        $variant = variantWith(['sku' => 'SKU-A', 'stock' => 3]);
        fakeBillbee([
            'GET orders' => [
                'Paging' => ['Page' => 1, 'TotalPages' => 1, 'TotalRows' => 1, 'PageSize' => 100],
                'Data' => [[
                    'BillBeeOrderId' => 501,
                    'OrderNumber' => 'A-1001',
                    'State' => 1,
                    'CreatedAt' => '2026-12-05T09:30:00',
                    'TotalCost' => 0.3,
                    'Currency' => 'EUR',
                    'TaxRate1' => 7,
                    'OrderItems' => [[
                        'BillbeeId' => 9001,
                        'Product' => ['Id' => 'P-1', 'SKU' => 'SKU-A'],
                        'Quantity' => 3,
                        'TotalPrice' => 0.3,
                        'TaxIndex' => 1,
                    ]],
                ]],
            ],
            'GET products/' => billbeeProduct(42, 'SKU-A', 0),
        ]);

        $this->artisan('billbee:orders', ['--since-minutes' => 15])->assertSuccessful();

        $order = Order::sole();
        $position = OrderPosition::sole();
        expect($order->total)->toBe('0.30')
            ->and($position->price)->toBe('0.10')
            ->and($position->tax_percent)->toBe('7.00')
            ->and($variant->fresh()->stock)->toBe(0)
            ->and($variant->fresh()->stock_synced_at)->not->toBeNull();
    });
});

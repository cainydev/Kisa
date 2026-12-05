<?php

use App\Domain\Catalog\Actions\PublishRecipeVersion;
use App\Domain\Catalog\DTOs\RecipeLineInput;
use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use App\Facades\Billbee;
use App\Jobs\ProcessBillbeeOutboxEntry;
use App\Jobs\SyncVariantFromBillbee;
use App\Models\Bag;
use App\Models\Bottle;
use App\Models\BottlePosition;
use App\Models\Certificate;
use App\Models\Delivery;
use App\Models\Herb;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Variant;
use BillbeeDe\BillbeeAPI\Billbee as BillbeeClient;
use BillbeeDe\BillbeeAPI\Config as BillbeeConfig;
use BillbeeDe\BillbeeAPI\Http\RetryPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Nyholm\Psr7\Response as Psr7Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests boot the application and hit the database, so they get the
| base TestCase plus a fresh schema per test. Add a second binding here if a
| suite is ever introduced that needs neither.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        // Never let a test reach the real Billbee: jobs that talk to it are
        // faked, and tests that need one run it against a fake client.
        Queue::fake([SyncVariantFromBillbee::class, ProcessBillbeeOutboxEntry::class]);
    })
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| Comparing Eloquent models with toBe() compares object identity, which fails
| for two instances of the same row. These expectations compare by key and
| report the certificate number on failure instead of a model dump.
|
*/

expect()->extend('toBeCertificate', function (Certificate $expected) {
    expect($this->value)->not->toBeNull(
        "Expected certificate [{$expected->certificate_number}], but none was resolved."
    );

    expect($this->value->is($expected))->toBeTrue(
        "Expected certificate [{$expected->certificate_number}], got [{$this->value->certificate_number}]."
    );

    return $this;
});

/*
|--------------------------------------------------------------------------
| Stock & traceability fixtures
|--------------------------------------------------------------------------
|
| Deterministic builders for the delivery → bag → bottling chain. They skip
| the BagFactory's random afterCreating discard and the Variant created hook
| that calls Billbee, so the characterization tests never depend on chance
| or the network.
|
*/

/**
 * The user that receives deliveries and runs bottlings in fixtures. User has
 * no factory, so it is created directly.
 */
function operatorUser(): User
{
    return User::first() ?? User::create([
        'name' => 'Operator',
        'email' => 'operator@example.test',
        'password' => bcrypt('secret'),
    ]);
}

function materialNamed(string $name): Herb
{
    return Herb::factory()->create(['name' => $name, 'fullname' => $name]);
}

/**
 * An active bag of the herb with nothing trashed yet.
 *
 * @param  array<string, mixed>  $attributes
 */
function containerOf(Herb $herb, int $size, array $attributes = []): Bag
{
    $bag = Bag::factory()->make([
        'herb_id' => $herb->id,
        'size' => $size,
        'trashed' => 0,
        'bio' => true,
        ...$attributes,
    ]);
    $bag->save();

    return $bag->fresh();
}

function deliveryOn(string $date, ?Supplier $supplier = null): Delivery
{
    return Delivery::factory()->create([
        'delivered_date' => $date,
        'supplier_id' => ($supplier ?? Supplier::factory()->create())->id,
        'user_id' => operatorUser()->id,
    ]);
}

/**
 * A variant of a new product blended from the given herbs, created without
 * the Billbee lookup.
 *
 * @param  array<int, float>  $recipe  herb id => percentage
 */
function productVariant(string $name, array $recipe, int $size = 100, int $stock = 0): Variant
{
    $compound = count($recipe) > 1;
    $type = ProductType::firstOrCreate(
        ['name' => $compound ? 'Blend' : 'Single'],
        ['compound' => $compound],
    );
    $product = Product::create(['name' => $name, 'product_type_id' => $type->id]);

    foreach ($recipe as $herbId => $percentage) {
        $product->herbs()->attach($herbId, ['percentage' => $percentage]);
    }

    // createQuietly skips the creating hook that provisions the catalog Item.
    return Variant::createQuietly([
        'item_id' => Item::createFinishedGood()->id,
        'product_id' => $product->id,
        'sku' => 'CHAR-'.$product->id,
        'size' => $size,
        'stock' => $stock,
    ]);
}

/**
 * Bottle units of the variant on a date, drawing each herb from the given bag.
 * Grams default to the recipe share; pass bag id => grams to override.
 *
 * @param  list<Bag>  $bags
 * @param  array<int, float>  $amounts
 */
function bottleFrom(Variant $variant, int $count, string $date, array $bags, array $amounts = []): BottlePosition
{
    $bottle = Bottle::create([
        'user_id' => operatorUser()->id,
        'date' => $date,
        'note' => 'Charakterisierung',
    ]);

    $position = BottlePosition::create([
        'bottle_id' => $bottle->id,
        'variant_id' => $variant->id,
        'count' => $count,
    ]);

    foreach ($bags as $bag) {
        Ingredient::create([
            'bottle_position_id' => $position->id,
            'herb_id' => $bag->herb_id,
            'bag_id' => $bag->id,
            'amount' => $amounts[$bag->id] ?? null,
        ]);
    }

    // Single-herb fillings take the bag's charge, which only exists once the
    // ingredient is linked; the app recomputes it at upload the same way.
    $position = $position->fresh();
    $position->update(['charge' => $position->getCharge()]);

    return $position->fresh();
}

/*
|--------------------------------------------------------------------------
| Stock ledger helpers
|--------------------------------------------------------------------------
*/

function locationId(LocationCode $code): int
{
    return StockLocation::byCode($code)->id;
}

/**
 * The ledger balance of a container at one location, as a DECIMAL(12,3) string.
 */
function containerOnHand(Bag $bag, LocationCode $at = LocationCode::Warehouse): string
{
    $balance = StockBalance::where('balance_key', StockBalance::makeKey(locationId($at), $bag->herb->item_id, $bag->lot_id, $bag->id))->first();

    return $balance === null ? '0.000' : Thousandths::format(Thousandths::parse($balance->getRawOriginal('quantity_on_hand')));
}

/**
 * Assert the whole ledger still balances.
 */
function expectLedgerReconciles(): void
{
    expect(app(InventoryLedger::class)->reconcile())->toBe([]);
}

/*
|--------------------------------------------------------------------------
| Production fixtures
|--------------------------------------------------------------------------
*/

/**
 * A product with a published recipe and one variant per fill size.
 *
 * @param  array<int, float>  $recipe  material (herb) id => percentage
 * @param  list<int>  $sizes
 */
function publishedProduct(string $name, array $recipe, array $sizes = [100]): Product
{
    $compound = count($recipe) > 1;
    $type = ProductType::firstOrCreate(['name' => $compound ? 'Blend' : 'Single'], ['compound' => $compound]);
    $product = Product::create(['name' => $name, 'product_type_id' => $type->id]);

    app(PublishRecipeVersion::class)->execute($product, collect($recipe)
        ->map(fn (float|int $percentage, int $herbId): RecipeLineInput => new RecipeLineInput(Herb::findOrFail($herbId)->item_id, $percentage))
        ->values()
        ->all());

    foreach ($sizes as $size) {
        Variant::createQuietly([
            'item_id' => Item::createFinishedGood()->id,
            'product_id' => $product->id,
            'sku' => "SKU-{$product->id}-{$size}",
            'size' => $size,
        ]);
    }

    return $product->fresh('variants');
}

/**
 * A released container of a material, received into the warehouse.
 */
function stockedContainer(Herb $material, string $charge, int $quantity, ?Supplier $supplier = null): Bag
{
    return app(ReceiveDelivery::class)->execute(
        supplierId: ($supplier ?? Supplier::factory()->create())->id,
        deliveredDate: CarbonImmutable::parse('2026-11-02'),
        bioInspection: ['approved' => true],
        bags: [new ReceivedContainerInput(itemId: $material->item_id, charge: $charge, quantity: $quantity)],
        recipientUserId: operatorUser()->id,
    )->bags->first();
}

function productionRun(string $date = '2026-12-04'): Bottle
{
    return Bottle::create(['user_id' => operatorUser()->id, 'date' => $date, 'note' => '']);
}

/*
|--------------------------------------------------------------------------
| Billbee fake
|--------------------------------------------------------------------------
*/

/**
 * Swap the Billbee facade for a real v4 client on an in-memory transport.
 * Each route is "METHOD path-fragment" => an array (sent as 200 JSON), a
 * response, or a callable taking the request. A route answering
 * 'network-error' simulates a lost connection. SDK retries and pacing are
 * off, so a test never sleeps. Returns the list of requests sent.
 *
 * @param  array<string, array<string, mixed>|ResponseInterface|callable|string>  $routes
 * @return ArrayObject<int, RequestInterface>
 */
function fakeBillbee(array $routes): ArrayObject
{
    $sent = new ArrayObject;

    $http = new class($routes, $sent) implements ClientInterface
    {
        /**
         * @param  array<string, mixed>  $routes
         * @param  ArrayObject<int, RequestInterface>  $sent
         */
        public function __construct(private array $routes, private ArrayObject $sent) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->sent->append($request);

            foreach ($this->routes as $route => $answer) {
                [$method, $fragment] = explode(' ', $route, 2);

                if ($request->getMethod() !== $method || ! str_contains((string) $request->getUri(), $fragment)) {
                    continue;
                }

                if ($answer === 'network-error') {
                    throw new class('Connection reset by peer', $request) extends RuntimeException implements NetworkExceptionInterface
                    {
                        public function __construct(string $message, private RequestInterface $request)
                        {
                            parent::__construct($message);
                        }

                        public function getRequest(): RequestInterface
                        {
                            return $this->request;
                        }
                    };
                }

                $answer = is_callable($answer) ? $answer($request) : $answer;

                return $answer instanceof ResponseInterface
                    ? $answer
                    : new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR));
            }

            return new Psr7Response(404, ['Content-Type' => 'application/json'], '{"ErrorCode":0,"Data":null}');
        }
    };

    Billbee::swap(new BillbeeClient(
        new BillbeeConfig(
            username: 'test',
            apiPassword: 'test',
            apiKey: 'test',
            retryPolicy: new RetryPolicy(maxAttempts: 1),
            requestsPerMinute: null,
        ),
        httpClient: $http,
    ));

    return $sent;
}

/**
 * A Billbee product as the API returns it.
 *
 * @return array<string, mixed>
 */
function billbeeProduct(int $id, string $sku, float $stock, ?string $ean = null): array
{
    return ['ErrorCode' => 0, 'Data' => ['Id' => $id, 'SKU' => $sku, 'EAN' => $ean, 'StockCurrent' => $stock]];
}

<?php

use App\Domain\Catalog\Actions\PublishRecipeVersion;
use App\Domain\Catalog\DTOs\RecipeLineInput;
use App\Domain\Catalog\Models\Item;
use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Reporting\Models\ItemForecast;
use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Services\InventoryLedger;
use App\Domain\Stock\Support\Thousandths;
use App\Facades\Billbee;
use App\Jobs\ProcessBillbeeOutboxEntry;
use App\Jobs\RefreshItemForecasts;
use App\Jobs\SyncVariantFromBillbee;
use App\Models\Bottle;
use App\Models\Certificate;
use App\Models\Delivery;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
        // Never let a test reach the real Billbee, and keep stock postings fast
        // by faking targeted forecast refreshes unless a test runs the job itself.
        Queue::fake([SyncVariantFromBillbee::class, ProcessBillbeeOutboxEntry::class, RefreshItemForecasts::class]);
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
| Deterministic builders for the delivery → container → batch chain. They
| skip the Variant created hook that calls Billbee, so the tests never depend
| on the network.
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

function materialNamed(string $name): Item
{
    return Item::createRawMaterial($name, $name);
}

/**
 * A bare container record of the material in its own supplier lot, with no
 * stock booked: for tests that post ledger documents themselves.
 *
 * @param  array<string, mixed>  $attributes
 */
function containerOf(Item $material, int $size, array $attributes = []): StockContainer
{
    $charge = $attributes['charge'] ?? 'C-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
    if ($material->default_supplier_id === null) {
        $material->update(['default_supplier_id' => Supplier::factory()->create()->id]);
    }

    $supplierId = $attributes['supplier_id'] ?? (isset($attributes['delivery_id'])
        ? Delivery::query()->whereKey($attributes['delivery_id'])->value('supplier_id')
        : $material->default_supplier_id);

    unset($attributes['supplier_id']);

    return StockContainer::create([
        'item_id' => $material->id,
        'lot_id' => Lot::resolveFor($material->id, $supplierId, $charge, (bool) ($attributes['bio'] ?? true))->id,
        'charge' => $charge,
        'bio' => true,
        'initial_quantity' => Thousandths::format(Thousandths::parse($size)),
        'specification' => 'geschnitten',
        'bestbefore' => '2027-12-31',
        ...$attributes,
    ])->fresh();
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
 * A variant of a new product with a published recipe, at the given Billbee
 * stock, created without the Billbee lookup.
 *
 * @param  array<int, float>  $recipe  material item id => percentage
 */
function productVariant(string $name, array $recipe, int $size = 100, int $stock = 0): Variant
{
    $variant = publishedProduct($name, $recipe, [$size])->variants->first();
    $variant->updateQuietly(['stock' => $stock]);

    return $variant->fresh();
}

/*
|--------------------------------------------------------------------------
| Legacy schema
|--------------------------------------------------------------------------
|
| Migration tests roll the schema back to before a migration, write rows the
| way the old code left them, and migrate forward again. Inside the test's
| transaction SQLite undoes all of it afterwards.
|
*/

/**
 * Migration files from (and including) the given one, oldest first.
 *
 * @return list<string>
 */
function migrationsFrom(string $first): array
{
    return collect(glob(database_path('migrations/*.php')))
        ->map(fn (string $path): string => basename($path, '.php'))
        ->filter(fn (string $name): bool => strcmp($name, $first) >= 0)
        ->sort()
        ->values()
        ->all();
}

function rollBackMigrationsFrom(string $first): void
{
    foreach (array_reverse(migrationsFrom($first)) as $name) {
        (require database_path("migrations/{$name}.php"))->down();
    }
}

function runMigrationsFrom(string $first): void
{
    foreach (migrationsFrom($first) as $name) {
        (require database_path("migrations/{$name}.php"))->up();
    }
}

/**
 * Insert a row the way pre-migration code left it, bypassing model hooks.
 *
 * @param  array<string, mixed>  $attributes
 */
function legacyRow(string $table, array $attributes): int
{
    $now = now();

    return DB::table($table)->insertGetId([...$attributes, 'created_at' => $attributes['created_at'] ?? $now, 'updated_at' => $attributes['updated_at'] ?? $now]);
}

/**
 * Switch to a private, fully migrated :memory: database without a wrapping
 * transaction, as a real `migrate` runs: SQLite ignores the foreign-key
 * switch around table rebuilds inside a transaction. Returns the connection
 * to switch back to.
 */
function useIsolatedDatabase(): string
{
    config(['database.connections.isolated' => [
        ...config('database.connections.sqlite'),
        'database' => ':memory:',
        'foreign_key_constraints' => true,
    ]]);

    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('isolated');
    Artisan::call('migrate', ['--database' => 'isolated']);

    return $previous;
}

function leaveIsolatedDatabase(string $previous): void
{
    DB::setDefaultConnection($previous);
    DB::purge('isolated');
}

/**
 * Run the migrations from $first up to and including $last.
 */
function runMigrationsBetween(string $first, string $last): void
{
    foreach (migrationsFrom($first) as $name) {
        if (strcmp($name, $last) > 0) {
            break;
        }

        (require database_path("migrations/{$name}.php"))->up();
    }
}

/** The first migration of the legacy retirement chain. */
const LEGACY_CHAIN_START = '2026_12_05_100000_consolidate_herbs_into_items';

/**
 * A raw material as the legacy catalog kept it: an item and its catalog row.
 *
 * @return array{item: int, row: int, name: string}
 */
function legacyMaterial(string $name, ?int $supplierId = null): array
{
    $item = legacyRow('items', [
        'type' => 'raw_material',
        'base_unit' => 'gram',
        'stock_source' => 'ledger',
        'is_lot_tracked' => true,
        'is_container_tracked' => true,
    ]);

    $row = legacyRow('herbs', [
        'item_id' => $item,
        'name' => $name,
        'fullname' => "{$name} geschnitten",
        'supplier_id' => $supplierId ?? Supplier::factory()->create()->id,
    ]);

    return ['item' => $item, 'row' => $row, 'name' => $name];
}

/**
 * A legacy container of the material in its own delivery (null: none) and
 * supplier lot. Attributes override the legacy columns (charge, trashed,
 * deleted_at, bio, ...).
 *
 * @param  array{item: int, row: int}  $material
 * @param  array<string, mixed>  $attributes
 */
function legacyContainer(array $material, int $size, ?string $deliveredOn = '2026-01-10', array $attributes = [], ?int $supplierId = null): int
{
    $supplierId ??= (int) DB::table('herbs')->where('id', $material['row'])->value('supplier_id');
    $charge = $attributes['charge'] ?? 'L-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);

    $deliveryId = $deliveredOn === null ? null : legacyRow('deliveries', [
        'delivered_date' => $deliveredOn,
        'bio_inspection' => json_encode(['approved' => true]),
        'supplier_id' => $supplierId,
        'user_id' => operatorUser()->id,
    ]);

    $lotId = DB::table('lots')
        ->where(['item_id' => $material['item'], 'supplier_id' => $supplierId, 'supplier_lot_number' => trim($charge)])
        ->value('id') ?? legacyRow('lots', [
            'item_id' => $material['item'],
            'supplier_id' => $supplierId,
            'supplier_lot_number' => trim($charge),
            'status' => $attributes['lot_status'] ?? 'unrestricted',
            'is_organic' => $attributes['bio'] ?? true,
        ]);

    unset($attributes['lot_status']);

    return legacyRow('bags', [
        'herb_id' => $material['row'],
        'lot_id' => $lotId,
        'delivery_id' => $deliveryId,
        'charge' => $charge,
        'bio' => true,
        'size' => $size,
        'specification' => 'geschnitten',
        'trashed' => 0,
        'bestbefore' => '2027-12-31',
        ...$attributes,
    ]);
}

/**
 * A product with a published recipe version (item id => percentage).
 *
 * @param  array<int, float>  $shares
 */
function legacyProduct(string $name, array $shares): int
{
    $type = ProductType::firstOrCreate(['name' => count($shares) > 1 ? 'Blend' : 'Single'], ['compound' => count($shares) > 1]);
    $product = legacyRow('products', ['name' => $name, 'product_type_id' => $type->id]);
    $version = legacyRow('recipe_versions', ['product_id' => $product, 'version' => 1, 'valid_from' => '2024-01-01 00:00:00']);

    foreach ($shares as $itemId => $percentage) {
        legacyRow('recipe_lines', ['recipe_version_id' => $version, 'item_id' => $itemId, 'percentage' => $percentage]);
    }

    return $product;
}

function legacyVariant(int $productId, int $size): int
{
    $item = legacyRow('items', [
        'type' => 'finished_good',
        'base_unit' => 'piece',
        'stock_source' => 'external',
        'is_lot_tracked' => false,
        'is_container_tracked' => false,
    ]);

    return legacyRow('variants', ['item_id' => $item, 'product_id' => $productId, 'size' => $size, 'sku' => "SKU-{$productId}-{$size}", 'stock' => 0]);
}

function legacyRun(string $date): int
{
    return legacyRow('bottles', ['user_id' => operatorUser()->id, 'date' => $date, 'note' => '']);
}

/**
 * A position as the old bottling screen left it, with its draws.
 *
 * @param  array<int, float>  $draws  legacy container id => grams
 */
function legacyPosition(int $runId, int $variantId, int $count, ?string $charge, array $draws = [], bool $uploaded = false): int
{
    $position = legacyRow('bottle_positions', [
        'bottle_id' => $runId,
        'variant_id' => $variantId,
        'count' => $count,
        'charge' => $charge,
        'uploaded' => $uploaded,
    ]);

    foreach ($draws as $containerId => $grams) {
        legacyRow('ingredients', [
            'bottle_position_id' => $position,
            'herb_id' => DB::table('bags')->where('id', $containerId)->value('herb_id'),
            'bag_id' => $containerId,
            'amount' => $grams,
        ]);
    }

    return $position;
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
function containerOnHand(StockContainer $container, LocationCode $at = LocationCode::Warehouse): string
{
    $balance = StockBalance::where('balance_key', StockBalance::makeKey(locationId($at), $container->item_id, $container->lot_id, $container->id))->first();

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
 * @param  array<int, float>  $recipe  material item id => percentage
 * @param  list<int>  $sizes
 */
function publishedProduct(string $name, array $recipe, array $sizes = [100]): Product
{
    $compound = count($recipe) > 1;
    $type = ProductType::firstOrCreate(['name' => $compound ? 'Blend' : 'Single'], ['compound' => $compound]);
    $product = Product::create(['name' => $name, 'product_type_id' => $type->id]);

    app(PublishRecipeVersion::class)->execute($product, collect($recipe)
        ->map(fn (float|int $percentage, int $itemId): RecipeLineInput => new RecipeLineInput($itemId, $percentage))
        ->values()
        ->all());

    foreach ($sizes as $size) {
        Variant::createQuietly([
            'item_id' => Item::createFinishedGood("{$name} {$size} g")->id,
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
function stockedContainer(Item $material, string $charge, int $quantity, ?Supplier $supplier = null): StockContainer
{
    return app(ReceiveDelivery::class)->execute(
        supplierId: ($supplier ?? Supplier::factory()->create())->id,
        deliveredDate: CarbonImmutable::parse('2026-11-02'),
        bioInspection: ['approved' => true],
        containers: [new ReceivedContainerInput(itemId: $material->id, charge: $charge, quantity: $quantity)],
        recipientUserId: operatorUser()->id,
    )->containers->first();
}

/**
 * Receive containers on a date: each entry is [material, charge, grams] with
 * optional ReceivedContainerInput overrides as a fourth element. Released by
 * default, so the goods land in the warehouse.
 *
 * @param  list<array{0: Item, 1: string, 2: int, 3?: array<string, mixed>}>  $containers
 * @param  array<string, mixed>  $inspection
 * @return Collection<int, StockContainer>
 */
function receivedOn(string $date, array $containers, ?Supplier $supplier = null, array $inspection = ['approved' => true]): Collection
{
    return app(ReceiveDelivery::class)->execute(
        supplierId: ($supplier ?? Supplier::factory()->create())->id,
        deliveredDate: CarbonImmutable::parse($date),
        bioInspection: $inspection,
        containers: array_map(fn (array $c): ReceivedContainerInput => new ReceivedContainerInput(...[
            'itemId' => $c[0]->id,
            'charge' => $c[1],
            'quantity' => $c[2],
            ...($c[3] ?? []),
        ]), $containers),
        recipientUserId: operatorUser()->id,
    )->containers->sortBy('id')->values();
}

/**
 * Post a batch of a product on a run date: units per variant and the grams
 * drawn per container (bag id => grams), accepting any weighing variance.
 *
 * @param  array<int, int>  $units  variant id => units
 * @param  array<int, int|float>  $draws  container id => grams
 */
function postedBatch(string $date, Product $product, array $units, array $draws, ?Bottle $run = null): ProductionBatch
{
    $batch = app(CreateProductionBatch::class)->execute(
        $run ?? productionRun($date),
        $product,
        collect($units)->map(fn (int $quantity, int $variantId): BatchOutputInput => new BatchOutputInput($variantId, $quantity))->values()->all(),
    );

    collect($draws)
        ->map(fn ($grams, int $containerId): array => ['container' => StockContainer::query()->findOrFail($containerId), 'grams' => $grams])
        ->groupBy(fn (array $draw): int => $draw['container']->item_id)
        ->each(fn ($group, int $itemId) => app(AllocateContainersToBatch::class)->execute(
            $batch,
            $itemId,
            $group->map(fn (array $draw): AllocationInput => new AllocationInput($draw['container']->id, $draw['grams']))->values()->all(),
        ));

    app(ConfirmBatch::class)->execute($batch);

    return app(PostProductionBatch::class)->execute($batch->fresh(), allowVariance: true);
}

function productionRun(string $date = '2026-12-04'): Bottle
{
    return Bottle::create(['user_id' => operatorUser()->id, 'date' => $date, 'note' => '']);
}

/**
 * A stored forecast for an item: a daily usage (or sales) rate and anything
 * else to override. Stock is never stored; it is always read live.
 *
 * @param  array<string, mixed>  $attributes
 */
function forecastFor(int $itemId, float $dailyRate, array $attributes = []): ItemForecast
{
    return ItemForecast::query()->updateOrCreate(['item_id' => $itemId], [
        'window_start' => today()->subYear(),
        'window_end' => today(),
        'generated_at' => now(),
        'usage_series' => [],
        'stock_series' => [],
        'avg_daily_usage' => $dailyRate,
        'forecast_daily_usage' => $dailyRate,
        ...$attributes,
    ]);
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

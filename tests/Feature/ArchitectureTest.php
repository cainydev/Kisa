<?php

use App\Domain\Catalog\Models\Item;
use App\Domain\Catalog\Models\RecipeVersion;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockDocument;
use App\Models\Bottle;
use App\Models\Delivery;
use App\Models\Product;
use App\Policies\BottlePolicy;
use App\Policies\DeliveryPolicy;
use App\Policies\ItemPolicy;
use App\Policies\LotPolicy;
use App\Policies\ProductionBatchPolicy;
use App\Policies\ProductPolicy;
use App\Policies\RecipeVersionPolicy;
use App\Policies\StockContainerPolicy;
use App\Policies\StockDocumentPolicy;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| Architecture guardrails
|--------------------------------------------------------------------------
|
| Baseline rules for the whole application, plus the module boundaries of
| App\Domain: Shared depends on nothing, Catalog sits below Stock, and Stock
| sits below Production. Rules on a namespace without classes yet (e.g.
| App\Domain\Production) pass vacuously and start guarding once it exists.
|
*/

arch('application code ships without debugging calls')
    ->expect('App')
    ->not->toUse(['dd', 'dump', 'ray', 'var_dump']);

arch('application code reads configuration instead of the environment')
    ->expect('App')
    ->not->toUse('env');

arch('domain modules stay independent of the UI and transport layers')
    ->expect('App\Domain')
    ->not->toUse([
        'App\Filament',
        'App\Livewire',
        'App\Http',
        'App\Mcp',
        'Filament',
        'Livewire',
    ]);

arch('the shared kernel depends on no domain module or legacy model')
    ->expect('App\Domain\Shared')
    ->not->toUse([
        'App\Domain\Catalog',
        'App\Domain\Stock',
        'App\Domain\Production',
        'App\Models',
        'BillbeeDe',
    ]);

arch('the catalog does not reach into stock or production')
    ->expect('App\Domain\Catalog')
    ->not->toUse([
        'App\Domain\Stock',
        'App\Domain\Production',
        'BillbeeDe',
    ]);

arch('stock does not reach into production')
    ->expect('App\Domain\Stock')
    ->not->toUse([
        'App\Domain\Production',
        'BillbeeDe',
    ]);

arch('production stays independent of the external sales system')
    ->expect('App\Domain\Production')
    ->not->toUse('BillbeeDe');

arch('models never talk to Billbee')
    ->expect('App\Models')
    ->not->toUse(['BillbeeDe', 'App\Facades\Billbee']);

arch('only the integration layer bridges to the sales system')
    ->expect(['App\Domain\Shared', 'App\Domain\Catalog', 'App\Domain\Stock', 'App\Domain\Production'])
    ->not->toUse(['BillbeeDe', 'App\Facades\Billbee', 'App\Domain\Integration']);

arch('reporting stays independent of the UI and the sales system')
    ->expect('App\Domain\Reporting')
    ->not->toUse([
        'App\Filament',
        'App\Livewire',
        'App\Http',
        'App\Mcp',
        'Filament',
        'Livewire',
        'BillbeeDe',
        'App\Facades\Billbee',
    ]);

arch('traceability stays independent of the UI and the sales system')
    ->expect('App\Domain\Traceability')
    ->not->toUse([
        'App\Filament',
        'App\Livewire',
        'App\Http',
        'App\Mcp',
        'Filament',
        'Livewire',
        'BillbeeDe',
        'App\Facades\Billbee',
        'App\Domain\Integration',
    ]);

arch('the catalog does not reach into reporting')
    ->expect('App\Domain\Catalog')
    ->not->toUse(['App\Domain\Reporting', 'App\Domain\Traceability']);

arch('stock does not reach into reporting or traceability')
    ->expect('App\Domain\Stock')
    ->not->toUse(['App\Domain\Reporting', 'App\Domain\Traceability']);

arch('the retired legacy inventory and bottling classes are gone')
    ->expect([
        'App\Models\Herb',
        'App\Models\Bag',
        'App\Models\BottlePosition',
        'App\Models\Ingredient',
        'App\Models\RecipeIngredient',
        'App\Traits\CachedAttributes',
        'App\Domain\Production\Services\LegacyBottlingBridge',
    ])
    ->not->toBeUsed();

it('keeps no legacy inventory class anywhere in the application', function () {
    $legacy = ['Herb', 'Bag', 'BottlePosition', 'Ingredient', 'RecipeIngredient', 'CachedAttributes', 'LegacyBottlingBridge'];

    $offenders = collect(Finder::create()->files()->in(app_path())->name('*.php'))
        ->filter(fn (SplFileInfo $file): bool => preg_match('/\b(?:class|trait|interface|enum)\s+(?:'.implode('|', $legacy).')\b|\\\\(?:'.implode('|', $legacy).')(?:;|::|\s)/', (string) file_get_contents($file->getPathname())) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});

it('registers a policy for every guarded domain model', function () {
    foreach ([
        StockDocument::class => StockDocumentPolicy::class,
        RecipeVersion::class => RecipeVersionPolicy::class,
        ProductionBatch::class => ProductionBatchPolicy::class,
        StockContainer::class => StockContainerPolicy::class,
        Delivery::class => DeliveryPolicy::class,
        Bottle::class => BottlePolicy::class,
        Item::class => ItemPolicy::class,
        Lot::class => LotPolicy::class,
        Product::class => ProductPolicy::class,
    ] as $model => $policy) {
        expect(Gate::getPolicyFor($model))->toBeInstanceOf($policy);
    }
});

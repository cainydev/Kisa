<?php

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

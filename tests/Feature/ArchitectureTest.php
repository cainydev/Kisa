<?php

/*
|--------------------------------------------------------------------------
| Architecture guardrails
|--------------------------------------------------------------------------
|
| Baseline rules for the whole application. The App\Domain rule is enforced
| ahead of time: Pest passes an expectation on a namespace without classes,
| so it costs nothing today and starts guarding the boundary the moment
| Phase 1 adds App\Domain\Stock. Module-to-module rules (e.g. which domains
| may reach into Stock) belong here once those modules exist.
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

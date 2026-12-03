<?php

use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\CreateBottlingTool;
use App\Mcp\Tools\GetBottlingTool;
use App\Mcp\Tools\ListBottlingsTool;
use App\Mcp\Tools\UpdateBottlingPositionTool;
use App\Models\Bag;
use App\Models\Bottle;
use App\Models\BottlePosition;
use App\Models\Herb;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->operator = User::create(['name' => 'Filling Operator', 'email' => 'filling@example.test', 'password' => bcrypt('secret')]);
    $this->actingAs($this->operator);
    $this->herb = Herb::factory()->create(['name' => 'Kamille']);
    $type = ProductType::create(['name' => 'Einzelkraut', 'compound' => false]);
    $product = Product::create(['name' => 'Kamillenblüten', 'product_type_id' => $type->id]);
    $product->herbs()->attach($this->herb->id, ['percentage' => 100]);
    [$this->small, $this->large] = Variant::withoutEvents(fn () => [
        Variant::create(['product_id' => $product->id, 'sku' => 'KAMI-50', 'size' => 50]),
        Variant::create(['product_id' => $product->id, 'sku' => 'KAMI-100', 'size' => 100]),
    ]);
    $this->input = [
        'request_id' => (string) Str::uuid(),
        'date' => '2026-12-03',
        'positions' => [['sku' => 'kami-50', 'count' => 8], ['variant_id' => $this->large->id, 'count' => 5]],
    ];
});

it('advertises the bottling tools through the authenticated MCP endpoint', function () {
    Passport::actingAs($this->operator, ['mcp:use']);

    $headers = [
        'Accept' => 'application/json, text/event-stream',
    ];
    $response = $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1, 'params' => ['per_page' => 50],
    ], $headers)->assertOk();

    expect(collect($response->json('result.tools'))->pluck('name')->all())->toContain(
        'create-bottling-tool', 'get-bottling-tool', 'list-bottlings-tool', 'update-bottling-position-tool',
    );

    $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 2,
        'params' => ['name' => 'create-bottling-tool', 'arguments' => $this->input],
    ], $headers)->assertOk()->assertJsonPath('result.structuredContent.user_id', $this->operator->id);
});

it('creates the ordered positions and retries without duplicating them', function () {
    KisServer::tool(CreateBottlingTool::class, $this->input)->assertOk();
    KisServer::tool(CreateBottlingTool::class, $this->input)->assertOk();

    $bottle = Bottle::sole();
    expect($bottle->user_id)->toBe($this->operator->id)
        ->and($bottle->date->toDateString())->toBe('2026-12-03')
        ->and($bottle->positions()->orderBy('id')->pluck('count')->all())->toBe([8, 5])
        ->and($bottle->positions()->where('uploaded', true)->count())->toBe(0);

    $changed = $this->input;
    $changed['positions'][0]['count'] = 7;
    KisServer::tool(CreateBottlingTool::class, $changed)->assertHasErrors();
    expect(BottlePosition::count())->toBe(2);
});

it('validates every variant before creating the bottling', function () {
    $this->input['positions'][1] = ['sku' => 'KAMI-NOT-FOUND', 'count' => 5];

    KisServer::tool(CreateBottlingTool::class, $this->input)->assertHasErrors();
    expect(Bottle::count())->toBe(0)
        ->and(BottlePosition::count())->toBe(0);
});

it('lists bottlings for a date and returns their persisted position details', function () {
    KisServer::tool(CreateBottlingTool::class, $this->input)->assertOk();
    $bottle = Bottle::sole();
    Bottle::create(['date' => '2026-12-04', 'user_id' => $this->operator->id]);

    KisServer::tool(ListBottlingsTool::class, ['date' => '2026-12-03'])
        ->assertOk()->assertSee('2026-12-03')->assertDontSee('2026-12-04');
    KisServer::tool(GetBottlingTool::class, ['bottling_id' => $bottle->id])
        ->assertOk()->assertSee('KAMI-50')->assertSee('KAMI-100');
});

it('assigns a bag, preserves the real charge and checks remaining grams on edits', function () {
    KisServer::tool(CreateBottlingTool::class, $this->input)->assertOk();
    $position = BottlePosition::where('variant_id', $this->small->id)->sole();
    $bag = Bag::factory()->create([
        'herb_id' => $this->herb->id,
        'size' => 500,
        'charge' => 'CAM-431',
        'bestbefore' => '2026-11-30',
        'bio' => false,
        'trashed' => 0,
    ]);
    $bag->restore();
    $bag->update(['trashed' => 0]);

    KisServer::tool(UpdateBottlingPositionTool::class, ['position_id' => $position->id, 'bag_ids' => [$bag->id]])
        ->assertOk();
    $position->refresh();
    expect($position->charge)->toBe('CAM-431')
        ->and($position->hasAllBags())->toBeTrue()
        ->and($position->ingredients()->sole()->amount)->toBe(400.0);
    KisServer::tool(GetBottlingTool::class, ['bottling_id' => $position->bottle_id])
        ->assertOk()->assertSee('CAM-431')->assertSee('2026-11-30');

    KisServer::tool(UpdateBottlingPositionTool::class, ['position_id' => $position->id, 'count' => 11])
        ->assertHasErrors();
    expect($position->fresh()->count)->toBe(8)
        ->and($position->ingredients()->sole()->amount)->toBe(400.0);

    $other = BottlePosition::where('variant_id', $this->large->id)->sole();
    KisServer::tool(UpdateBottlingPositionTool::class, [
        'position_id' => $other->id, 'count' => 2, 'bag_ids' => [$bag->id],
    ])->assertSee('has 100 g left');
    expect($other->ingredients()->count())->toBe(0);

    KisServer::tool(UpdateBottlingPositionTool::class, ['position_id' => $position->id, 'bag_ids' => []])
        ->assertOk();
    expect($position->fresh()->charge)->toBeNull()
        ->and($position->ingredients()->count())->toBe(0);
});

it('prevents edits after a position is uploaded to stock', function () {
    KisServer::tool(CreateBottlingTool::class, $this->input)->assertOk();
    $position = BottlePosition::where('variant_id', $this->small->id)->sole();
    $position->update(['uploaded' => true]);

    KisServer::tool(UpdateBottlingPositionTool::class, ['position_id' => $position->id, 'count' => 3])
        ->assertHasErrors();
    expect($position->fresh()->count)->toBe(8);
});

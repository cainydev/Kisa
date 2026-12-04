<?php

use App\Domain\Stock\Models\Lot;
use App\Models\Bag;
use App\Models\Delivery;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Supplier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Phase 1 migrations, oldest first.
 *
 * @return list<Migration>
 */
function phaseOneMigrations(): array
{
    return array_map(
        fn (string $name): Migration => require database_path("migrations/{$name}.php"),
        [
            '2026_12_04_184309_create_items_table',
            '2026_12_04_184310_create_recipe_versions_table',
            '2026_12_04_184311_create_lots_table',
            '2026_12_04_184312_create_number_sequences_table',
        ],
    );
}

function rollBackPhaseOne(): void
{
    foreach (array_reverse(phaseOneMigrations()) as $migration) {
        $migration->down();
    }
}

function migratePhaseOne(): void
{
    foreach (phaseOneMigrations() as $migration) {
        $migration->up();
    }
}

/**
 * Insert a row the way pre-Phase-1 code left it, bypassing model hooks that
 * expect the new columns.
 *
 * @param  array<string, mixed>  $attributes
 */
function legacyRow(string $table, array $attributes): int
{
    $now = now();

    return DB::table($table)->insertGetId([...$attributes, 'created_at' => $now, 'updated_at' => $now]);
}

function legacyHerb(string $name, int $supplierId): int
{
    return legacyRow('herbs', ['name' => $name, 'fullname' => $name, 'supplier_id' => $supplierId]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function legacyBag(int $herbId, string $charge, ?int $deliveryId, array $attributes = []): int
{
    return legacyRow('bags', [
        'herb_id' => $herbId,
        'charge' => $charge,
        'delivery_id' => $deliveryId,
        'bio' => true,
        'size' => 1000,
        'specification' => 'geschnitten',
        'trashed' => 0,
        'bestbefore' => '2027-12-31',
        ...$attributes,
    ]);
}

function legacyDelivery(Supplier $supplier, bool $approved): int
{
    return Delivery::factory()->create([
        'delivered_date' => '2026-01-10',
        'supplier_id' => $supplier->id,
        'user_id' => operatorUser()->id,
        'bio_inspection' => ['approved' => $approved],
    ])->id;
}

function lotOf(int $bagId): ?int
{
    return DB::table('bags')->where('id', $bagId)->value('lot_id');
}

beforeEach(function () {
    // SQLite rebuilds a table for ->change() and drops the old one. Laravel
    // switches foreign keys off around that, but SQLite ignores the switch
    // inside a transaction, so the RefreshDatabase transaction would let
    // herb_product rows cascade away. Migrate a private :memory: database
    // without a wrapping transaction instead, as a real `migrate` does.
    config(['database.connections.phase_one' => [
        ...config('database.connections.sqlite'),
        'database' => ':memory:',
        'foreign_key_constraints' => true,
    ]]);
    $this->previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('phase_one');
    Artisan::call('migrate', ['--database' => 'phase_one']);

    rollBackPhaseOne();

    $this->galke = Supplier::factory()->create(['shortname' => 'Galke']);
    $this->other = Supplier::factory()->create(['shortname' => 'Andere']);

    $this->kamille = legacyHerb('Kamille', $this->galke->id);
    $this->minze = legacyHerb('Minze', $this->galke->id);

    $approved = legacyDelivery($this->galke, approved: true);
    $laterApproved = legacyDelivery($this->galke, approved: true);
    $otherSupplier = legacyDelivery($this->other, approved: true);
    $unreleased = legacyDelivery($this->galke, approved: false);

    $this->bags = [
        'kamille 57989' => legacyBag($this->kamille, '57989', $approved, ['bestbefore' => '2027-03-31']),
        'kamille 57989 again, discarded' => legacyBag($this->kamille, '57989 ', $laterApproved, [
            'bestbefore' => '2027-06-30',
            'trashed' => 400,
            'deleted_at' => now(),
        ]),
        'minze 57989' => legacyBag($this->minze, '57989', $approved),
        'kamille 33223 galke' => legacyBag($this->kamille, '33223', $approved),
        'kamille 33223 other' => legacyBag($this->kamille, '33223', $otherSupplier),
        'kamille qs-7' => legacyBag($this->kamille, 'qs-7', $unreleased),
        'kamille QS-7' => legacyBag($this->kamille, 'QS-7', $unreleased),
        'minze used' => legacyBag($this->minze, 'USED-1', $unreleased),
        'kamille loose conventional' => legacyBag($this->kamille, 'LOSE', null, ['bio' => false]),
    ];

    $type = ProductType::create(['name' => 'Mischung', 'compound' => true]);
    $this->blend = Product::create(['name' => 'Abendtee', 'product_type_id' => $type->id]);
    $this->doubled = Product::create(['name' => 'Doppelt', 'product_type_id' => $type->id]);
    $this->plain = Product::create(['name' => 'Ohne Rezept', 'product_type_id' => $type->id]);

    DB::table('herb_product')->insert([
        ['product_id' => $this->blend->id, 'herb_id' => $this->kamille, 'percentage' => 60, 'created_at' => '2024-05-01 12:00:00', 'updated_at' => null],
        ['product_id' => $this->blend->id, 'herb_id' => $this->minze, 'percentage' => 40, 'created_at' => '2024-03-01 08:00:00', 'updated_at' => null],
        ['product_id' => $this->doubled->id, 'herb_id' => $this->kamille, 'percentage' => 50, 'created_at' => null, 'updated_at' => null],
        ['product_id' => $this->doubled->id, 'herb_id' => $this->kamille, 'percentage' => 50, 'created_at' => null, 'updated_at' => null],
    ]);

    $this->variant = legacyRow('variants', ['product_id' => $this->blend->id, 'size' => 100, 'sku' => 'ABEND-100', 'stock' => -2]);

    $bottle = legacyRow('bottles', ['user_id' => operatorUser()->id, 'date' => '2026-02-01', 'note' => '']);
    $position = legacyRow('bottle_positions', ['bottle_id' => $bottle, 'variant_id' => $this->variant, 'count' => 1]);
    legacyRow('ingredients', [
        'bottle_position_id' => $position,
        'herb_id' => $this->minze,
        'bag_id' => $this->bags['minze used'],
        'amount' => 40,
    ]);
});

afterEach(function () {
    DB::setDefaultConnection($this->previousConnection);
    DB::purge('phase_one');
});

describe('items backfill', function () {
    it('gives every herb and variant its own item', function () {
        migratePhaseOne();

        $herbItems = DB::table('herbs')->join('items', 'items.id', '=', 'herbs.item_id')->pluck('items.type', 'herbs.id');
        $variantItem = DB::table('items')->where('id', DB::table('variants')->where('id', $this->variant)->value('item_id'))->first();

        expect($herbItems->all())->toBe([$this->kamille => 'herb', $this->minze => 'herb'])
            ->and($variantItem->type)->toBe('variant')
            ->and($variantItem->base_unit)->toBe('piece')
            ->and($variantItem->stock_source)->toBe('external')
            ->and(DB::table('items')->count())->toBe(3);
    });

    it('makes the item link mandatory', function () {
        migratePhaseOne();

        expect(fn () => DB::table('herbs')->insert(['name' => 'Ohne', 'fullname' => 'Ohne', 'supplier_id' => $this->galke->id]))
            ->toThrow(QueryException::class);
    });
});

describe('recipe backfill', function () {
    it('turns each legacy recipe into version 1 dated by its oldest row', function () {
        migratePhaseOne();

        $version = Product::find($this->blend->id)->activeRecipeVersion;

        expect($version->version)->toBe(1)
            ->and($version->valid_from->toDateTimeString())->toBe('2024-03-01 08:00:00')
            ->and($version->note)->toBe('Initial backfill from herb_product')
            ->and($version->created_by)->toBeNull()
            ->and($version->lines->mapWithKeys(fn ($line) => [$line->item->herb->name => $line->percentage])->all())
            ->toBe(['Kamille' => '60.000', 'Minze' => '40.000']);
    });

    it('merges a herb listed twice into one line with the summed share', function () {
        migratePhaseOne();

        $lines = Product::find($this->doubled->id)->activeRecipeVersion->lines;

        expect($lines)->toHaveCount(1)
            ->and($lines->first()->percentage)->toBe('100.000');
    });

    it('falls back to the product creation time without pivot timestamps', function () {
        migratePhaseOne();

        expect(Product::find($this->doubled->id)->activeRecipeVersion->valid_from->toDateTimeString())
            ->toBe($this->doubled->created_at->toDateTimeString());
    });

    it('creates no version for a product without a recipe', function () {
        migratePhaseOne();

        expect(Product::find($this->plain->id)->recipeVersions()->count())->toBe(0)
            ->and(DB::table('herb_product')->count())->toBe(4);
    });
});

describe('lots backfill', function () {
    it('links every bag, discarded ones included, to a lot', function () {
        migratePhaseOne();

        expect(DB::table('bags')->whereNull('lot_id')->count())->toBe(0)
            ->and(Lot::count())->toBe(7);
    });

    it('groups one supplier charge across deliveries and keeps each sack MHD', function () {
        migratePhaseOne();

        $first = Bag::withTrashed()->find($this->bags['kamille 57989']);
        $discarded = Bag::withTrashed()->find($this->bags['kamille 57989 again, discarded']);

        expect($discarded->lot_id)->toBe($first->lot_id)
            ->and($first->lot->supplier_lot_number)->toBe('57989')
            ->and($first->lot->bags)->toHaveCount(2)
            ->and($first->bestbefore->toDateString())->toBe('2027-03-31')
            ->and($discarded->bestbefore->toDateString())->toBe('2027-06-30');
    });

    it('separates a shared charge by herb and by supplier', function () {
        migratePhaseOne();

        expect(lotOf($this->bags['minze 57989']))->not->toBe(lotOf($this->bags['kamille 57989']))
            ->and(lotOf($this->bags['kamille 33223 other']))->not->toBe(lotOf($this->bags['kamille 33223 galke']))
            ->and(Lot::find(lotOf($this->bags['kamille 33223 other']))->supplier_id)->toBe($this->other->id);
    });

    it('groups charges that differ only in case, as MariaDB would', function () {
        migratePhaseOne();

        expect(lotOf($this->bags['kamille QS-7']))->toBe(lotOf($this->bags['kamille qs-7']))
            ->and(Lot::find(lotOf($this->bags['kamille qs-7']))->supplier_lot_number)->toBe('qs-7');
    });

    it('holds an unreleased, untouched lot in quality inspection', function () {
        migratePhaseOne();

        expect(Lot::find(lotOf($this->bags['kamille qs-7']))->status->value)->toBe('quality_inspection')
            ->and(Lot::find(lotOf($this->bags['minze used']))->status->value)->toBe('unrestricted')
            ->and(Lot::find(lotOf($this->bags['kamille 57989']))->status->value)->toBe('unrestricted');
    });

    it('takes the herb supplier and bio flag for a loose conventional bag', function () {
        migratePhaseOne();

        $lot = Lot::find(lotOf($this->bags['kamille loose conventional']));

        expect($lot->supplier_id)->toBe($this->galke->id)
            ->and($lot->is_organic)->toBeFalse();
    });

    it('uses the delivery supplier when the herb points at a missing supplier', function () {
        $orphan = legacyHerb('Waise', 999999);
        $bag = legacyBag($orphan, 'W-1', legacyDelivery($this->other, approved: true));

        migratePhaseOne();

        expect(Lot::find(lotOf($bag))->supplier_id)->toBe($this->other->id);
    });

    it('stops with the offending bags when no supplier can be resolved', function () {
        $orphan = legacyHerb('Waise', 999999);
        $bag = legacyBag($orphan, 'W-1', null);

        expect(fn () => migratePhaseOne())
            ->toThrow(RuntimeException::class, "Cannot resolve a supplier for bags #{$bag}.");
    });
});

describe('round trip', function () {
    it('rolls back to the legacy schema and migrates up to the same result', function () {
        migratePhaseOne();
        $lotsBefore = DB::table('lots')->orderBy('id')->get(['item_id', 'supplier_id', 'supplier_lot_number', 'status']);

        rollBackPhaseOne();

        expect(Schema::hasTable('items'))->toBeFalse()
            ->and(Schema::hasTable('lots'))->toBeFalse()
            ->and(Schema::hasColumn('bags', 'lot_id'))->toBeFalse()
            ->and(Schema::hasColumn('herbs', 'item_id'))->toBeFalse()
            ->and(Schema::hasColumn('variants', 'stock_synced_at'))->toBeFalse();

        migratePhaseOne();

        expect(DB::table('lots')->orderBy('id')->get(['item_id', 'supplier_id', 'supplier_lot_number', 'status']))
            ->toEqual($lotsBefore)
            ->and(DB::table('bags')->whereNull('lot_id')->count())->toBe(0);
    });
});

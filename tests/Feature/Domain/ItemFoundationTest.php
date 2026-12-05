<?php

use App\Domain\Catalog\DTOs\StockSnapshot;
use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * A variant created through Eloquent events, as the app does, with Billbee
 * unreachable so its created hook finds nothing.
 */
function plainVariant(int $stock = 0): Variant
{
    $type = ProductType::firstOrCreate(['name' => 'Single'], ['compound' => false]);
    $product = Product::create(['name' => 'Product A', 'product_type_id' => $type->id]);

    return Variant::create(['product_id' => $product->id, 'size' => 100, 'stock' => $stock]);
}

describe('item provisioning', function () {
    it('creates a raw material as a gram-based, ledger-stocked, lot and container tracked item', function () {
        $item = Item::createRawMaterial('Material A', 'Material A geschnitten');

        expect($item)->toBeInstanceOf(Item::class)
            ->and($item->type)->toBe(ItemType::RawMaterial)
            ->and($item->base_unit)->toBe(UnitOfMeasure::Gram)
            ->and($item->stock_source)->toBe(StockSource::Ledger)
            ->and($item->is_lot_tracked)->toBeTrue()
            ->and($item->is_container_tracked)->toBeTrue()
            ->and($item->name)->toBe('Material A')
            ->and($item->full_name)->toBe('Material A geschnitten');
    });

    it('gives a new variant a piece-based, externally stocked, untracked item', function () {
        $variant = plainVariant();
        $item = $variant->item;

        expect($item->type)->toBe(ItemType::FinishedGood)
            ->and($item->base_unit)->toBe(UnitOfMeasure::Piece)
            ->and($item->stock_source)->toBe(StockSource::External)
            ->and($item->is_lot_tracked)->toBeFalse()
            ->and($item->is_container_tracked)->toBeFalse()
            ->and($item->variant->is($variant))->toBeTrue()
            ->and($item->name)->toBe('Product A 100 g');
    });

    it('gives every variant its own item', function () {
        expect(array_unique([plainVariant()->item_id, plainVariant()->item_id]))->toHaveCount(2);
    });

    it('keeps an item that was assigned to a variant explicitly', function () {
        $item = Item::createFinishedGood('Product X 100 g');
        $product = Product::create(['name' => 'Product X', 'product_type_id' => ProductType::firstOrCreate(['name' => 'Single'])->id]);

        expect(Variant::create(['item_id' => $item->id, 'product_id' => $product->id, 'size' => 100])->item_id)->toBe($item->id);
    });

    it('renames the finished-good item with its product and size', function () {
        $variant = plainVariant();

        $variant->product->update(['name' => 'Product Z']);
        $variant->update(['size' => 250]);

        expect($variant->item->fresh()->name)->toBe('Product Z 250 g');
    });

    it('scopes raw materials and finished goods', function () {
        $material = materialNamed('Material A');
        $variant = plainVariant();

        expect(Item::query()->rawMaterials()->pluck('id')->all())->toBe([$material->id])
            ->and(Item::query()->finishedGoods()->pluck('id')->all())->toBe([$variant->item_id]);
    });

    it('labels the units', function () {
        expect(UnitOfMeasure::Gram->symbol())->toBe('g')
            ->and(UnitOfMeasure::Piece->symbol())->toBe('Stk.');
    });
});

describe('variant stock snapshot', function () {
    it('reports the Billbee stock as an external piece count', function () {
        $variant = plainVariant(stock: -4);
        $variant->update(['stock_synced_at' => '2026-12-01 08:30:00']);

        $snapshot = $variant->fresh()->stockSnapshot();

        expect($snapshot)->toBeInstanceOf(StockSnapshot::class)
            ->and($snapshot->quantity)->toBe(-4.0)
            ->and($snapshot->unit)->toBe(UnitOfMeasure::Piece)
            ->and($snapshot->isExternal())->toBeTrue()
            ->and($snapshot->isLedger())->toBeFalse()
            ->and($snapshot->asOf)->toBeInstanceOf(CarbonImmutable::class)
            ->and($snapshot->asOf->toDateTimeString())->toBe('2026-12-01 08:30:00');
    });

    it('has no sync time for a variant that was never synced', function () {
        expect(plainVariant()->stockSnapshot()->asOf)->toBeNull();
    });
});

describe('item integrity', function () {
    it('refuses to delete an item a lot still points at', function () {
        $container = containerOf(materialNamed('Material A'), 100);

        expect(fn () => $container->item->delete())->toThrow(QueryException::class);
        expect(Item::whereKey($container->item_id)->exists())->toBeTrue();
    });

    it('refuses to delete an item a variant still points at', function () {
        $variant = plainVariant();

        expect(fn () => $variant->item->delete())->toThrow(QueryException::class);
    });

    it('refuses to share one item between two variants', function () {
        $variant = plainVariant();

        expect(fn () => Variant::create(['item_id' => $variant->item_id, 'product_id' => $variant->product_id, 'size' => 250]))->toThrow(QueryException::class);
    });
});

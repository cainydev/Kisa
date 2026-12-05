<?php

use App\Domain\Catalog\Actions\PublishRecipeVersion;
use App\Domain\Catalog\DTOs\RecipeLineInput;
use App\Domain\Catalog\Models\RecipeVersion;
use App\Domain\Production\Actions\CancelBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\ReverseProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Models\StockDocument;
use App\Filament\Resources\Containers\Pages\ListContainers;
use App\Filament\Resources\Items\Pages\EditItem;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Bottle;
use App\Models\Product;
use App\Models\ProductType;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = operatorUser();
    $this->actingAs($this->user);

    $this->material = materialNamed('Material A');
    $this->product = publishedProduct('Product A', [$this->material->id => 100]);
    $this->variant = $this->product->variants->first();
});

function draftIn(?Bottle $run = null): ProductionBatch
{
    return app(CreateProductionBatch::class)->execute($run ?? productionRun(), test()->product, [new BatchOutputInput(test()->variant->id, 1)]);
}

describe('immutable records', function () {
    it('lets stock documents be read and posted but never changed or deleted', function () {
        stockedContainer($this->material, 'A-1', 1000);
        $document = StockDocument::query()->sole();

        expect($this->user->can('viewAny', StockDocument::class))->toBeTrue()
            ->and($this->user->can('view', $document))->toBeTrue()
            ->and($this->user->can('create', StockDocument::class))->toBeTrue()
            ->and($this->user->can('update', $document))->toBeFalse()
            ->and($this->user->can('delete', $document))->toBeFalse()
            ->and($this->user->can('forceDelete', $document))->toBeFalse()
            ->and($this->user->can('deleteAny', StockDocument::class))->toBeFalse();
    });

    it('lets recipe versions be read and published but never changed or deleted', function () {
        $version = $this->product->activeRecipeVersion;

        expect($this->user->can('viewAny', RecipeVersion::class))->toBeTrue()
            ->and($this->user->can('view', $version))->toBeTrue()
            ->and($this->user->can('create', RecipeVersion::class))->toBeTrue()
            ->and($this->user->can('update', $version))->toBeFalse()
            ->and($this->user->can('delete', $version))->toBeFalse();
    });
});

describe('production batches', function () {
    it('can be changed while mutable and deleted only as a draft', function () {
        $draft = draftIn();
        $confirmed = app(ConfirmBatch::class)->execute(draftIn());

        expect($this->user->can('update', $draft))->toBeTrue()
            ->and($this->user->can('delete', $draft))->toBeTrue()
            ->and($this->user->can('update', $confirmed))->toBeTrue()
            ->and($this->user->can('delete', $confirmed))->toBeFalse();
    });

    it('protects posted and reversed batches', function () {
        $container = stockedContainer($this->material, 'A-1', 1000);
        $posted = postedBatch('2026-12-04', $this->product, [$this->variant->id => 1], [$container->id => 100]);
        $reversed = app(ReverseProductionBatch::class)->execute(
            postedBatch('2026-12-04', $this->product, [$this->variant->id => 1], [$container->id => 100]),
            allowSyncedOutputs: true,
        );

        expect($this->user->can('update', $posted))->toBeFalse()
            ->and($this->user->can('delete', $posted))->toBeFalse()
            ->and($this->user->can('update', $reversed))->toBeFalse()
            ->and($this->user->can('delete', $reversed))->toBeFalse();
    });
});

describe('stock containers', function () {
    it('are never deleted, only closed through the ledger', function () {
        $container = stockedContainer($this->material, 'A-1', 1000);

        expect($this->user->can('view', $container))->toBeTrue()
            ->and($this->user->can('update', $container))->toBeTrue()
            ->and($this->user->can('delete', $container))->toBeFalse()
            ->and($this->user->can('forceDelete', $container))->toBeFalse()
            ->and($this->user->can('deleteAny', $container::class))->toBeFalse();

        Livewire::test(ListContainers::class)
            ->assertActionDoesNotExist(TestAction::make('delete')->table($container))
            ->assertActionVisible(TestAction::make('discard')->table($container));
    });
});

describe('deliveries', function () {
    it('can be deleted only while it has no received containers', function () {
        $empty = deliveryOn('2026-12-04');

        expect($this->user->can('delete', $empty))->toBeTrue();

        $container = stockedContainer($this->material, 'A-1', 1000);

        expect($this->user->can('delete', $container->delivery))->toBeFalse();
    });

    it('stay protected once a container fed production even after reversal', function () {
        $container = stockedContainer($this->material, 'A-1', 1000);
        app(ReverseProductionBatch::class)->execute(
            postedBatch('2026-12-04', $this->product, [$this->variant->id => 1], [$container->id => 100]),
            allowSyncedOutputs: true,
        );

        expect($this->user->can('delete', $container->delivery->fresh()))->toBeFalse();
    });
});

describe('production runs', function () {
    it('can be deleted while all batches are drafts or cancelled', function () {
        $run = productionRun();
        draftIn($run);
        app(CancelBatch::class)->execute(app(ConfirmBatch::class)->execute(draftIn($run)));

        expect($this->user->can('delete', $run))->toBeTrue();
    });

    it('are protected once a batch is confirmed or posted', function () {
        $confirmedRun = productionRun();
        app(ConfirmBatch::class)->execute(draftIn($confirmedRun));

        $postedRun = productionRun();
        $container = stockedContainer($this->material, 'A-1', 1000);
        postedBatch('2026-12-04', $this->product, [$this->variant->id => 1], [$container->id => 100], $postedRun);

        expect($this->user->can('delete', $confirmedRun))->toBeFalse()
            ->and($this->user->can('delete', $postedRun))->toBeFalse();
    });
});

describe('catalog records', function () {
    it('lets an unused material be deleted but not one in a recipe or in stock', function () {
        $unused = materialNamed('Material B');
        $stocked = materialNamed('Material C');
        stockedContainer($stocked, 'C-1', 100);

        expect($this->user->can('delete', $unused))->toBeTrue()
            ->and($this->user->can('delete', $this->material))->toBeFalse()
            ->and($this->user->can('delete', $stocked))->toBeFalse();

        Livewire::test(EditItem::class, ['record' => $this->material->id])->assertActionHidden('delete');
        Livewire::test(EditItem::class, ['record' => $unused->id])->assertActionVisible('delete');
    });

    it('never lets a lot be deleted', function () {
        $lot = stockedContainer($this->material, 'A-1', 100)->lot;

        expect($this->user->can('delete', $lot))->toBeFalse();
    });

    it('lets a product be deleted only before it has a recipe, variants or batches', function () {
        $bare = Product::create(['name' => 'Product B', 'product_type_id' => ProductType::firstOrCreate(['name' => 'Single'])->id]);
        $recipeOnly = Product::create(['name' => 'Product C', 'product_type_id' => $bare->product_type_id]);
        app(PublishRecipeVersion::class)->execute($recipeOnly, [new RecipeLineInput($this->material->id, 100)]);

        expect($this->user->can('delete', $bare))->toBeTrue()
            ->and($this->user->can('delete', $recipeOnly))->toBeFalse()
            ->and($this->user->can('delete', $this->product))->toBeFalse();

        Livewire::test(EditProduct::class, ['record' => $this->product->id])->assertActionHidden('delete');
    });
});

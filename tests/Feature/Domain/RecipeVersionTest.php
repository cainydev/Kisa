<?php

use App\Domain\Catalog\Actions\PublishRecipeVersion;
use App\Domain\Catalog\DTOs\RecipeLineInput;
use App\Domain\Catalog\Models\Item;
use App\Domain\Catalog\Models\RecipeLine;
use App\Domain\Catalog\Models\RecipeVersion;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Mcp\Servers\KisServer;
use App\Mcp\Tools\SetProductRecipeTool;
use App\Models\Herb;
use App\Models\Product;
use App\Models\ProductType;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-04 09:00:00');

    $this->materialA = materialNamed('Material A');
    $this->materialB = materialNamed('Material B');
    $this->materialC = materialNamed('Material C');

    $this->type = ProductType::create(['name' => 'Blend', 'compound' => true]);
    $this->product = Product::create(['name' => 'Blend A', 'product_type_id' => $this->type->id]);
});

/**
 * Recipe lines from herb => percentage pairs.
 *
 * @param  array<int, array{0: Herb, 1: float|string}>  $shares
 * @return list<RecipeLineInput>
 */
function recipeOf(array $shares): array
{
    return array_map(fn (array $share): RecipeLineInput => new RecipeLineInput($share[0]->item_id, $share[1]), $shares);
}

function publishRecipe(Product $product, array $shares, ...$options): RecipeVersion
{
    return app(PublishRecipeVersion::class)->execute($product, recipeOf($shares), ...$options);
}

/**
 * The legacy pivot as herb id => percentage.
 *
 * @return array<int, float>
 */
function legacyRecipe(Product $product): array
{
    return $product->herbs()->orderBy('herbs.id')->get()
        ->mapWithKeys(fn (Herb $herb): array => [$herb->id => (float) $herb->pivot->percentage])
        ->all();
}

describe('publishing a recipe', function () {
    it('creates version 1 with its lines, author and note', function () {
        $actor = operatorUser();

        $version = publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]], $actor, 'Erstrezeptur');

        expect($version->version)->toBe(1)
            ->and($version->valid_from->toDateTimeString())->toBe('2026-12-04 09:00:00')
            ->and($version->superseded_at)->toBeNull()
            ->and($version->created_by)->toBe($actor->id)
            ->and($version->creator->is($actor))->toBeTrue()
            ->and($version->note)->toBe('Erstrezeptur')
            ->and($version->lines->pluck('percentage', 'item_id')->all())->toBe([
                $this->materialA->item_id => '60.000',
                $this->materialB->item_id => '40.000',
            ])
            ->and($this->product->activeRecipeVersion->is($version))->toBeTrue();
    });

    it('mirrors the recipe into the legacy herb_product pivot', function () {
        publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);

        expect(legacyRecipe($this->product))->toBe([
            $this->materialA->id => 60.0,
            $this->materialB->id => 40.0,
        ]);
    });

    it('supersedes the active version when the recipe changes', function () {
        $first = publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);
        CarbonImmutable::setTestNow('2026-12-05 10:00:00');

        $second = publishRecipe($this->product, [[$this->materialA, 50], [$this->materialC, 50]]);

        expect($second->version)->toBe(2)
            ->and($first->fresh()->superseded_at->toDateTimeString())->toBe('2026-12-05 10:00:00')
            ->and($second->valid_from->toDateTimeString())->toBe('2026-12-05 10:00:00')
            ->and($this->product->fresh()->activeRecipeVersion->is($second))->toBeTrue()
            ->and($first->fresh()->lines)->toHaveCount(2)
            ->and(legacyRecipe($this->product))->toBe([
                $this->materialA->id => 50.0,
                $this->materialC->id => 50.0,
            ]);
    });

    it('keeps the active version when the same recipe is published again', function () {
        $first = publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);

        $again = publishRecipe($this->product, [[$this->materialB, '40.000'], [$this->materialA, '60']]);

        expect($again->is($first))->toBeTrue()
            ->and(RecipeVersion::count())->toBe(1)
            ->and($first->fresh()->superseded_at)->toBeNull();
    });

    it('repairs a drifted legacy pivot on an unchanged publish', function () {
        publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);
        $this->product->herbs()->detach($this->materialB->id);

        publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);

        expect(legacyRecipe($this->product))->toHaveKey($this->materialB->id, 40.0);
    });

    it('keeps three decimals of precision', function () {
        $version = publishRecipe($this->product, [[$this->materialA, 33.333], [$this->materialB, 33.333], [$this->materialC, 33.334]]);

        expect($version->lines->pluck('percentage')->all())->toBe(['33.333', '33.333', '33.334']);
    });
});

describe('rejecting a recipe', function () {
    it('rejects invalid recipes without writing anything', function (Closure $lines, string $message) {
        $this->product->herbs()->attach($this->materialA->id, ['percentage' => 100]);

        expect(fn () => app(PublishRecipeVersion::class)->execute($this->product, $lines()))
            ->toThrow(DomainException::class, $message);

        expect(RecipeVersion::count())->toBe(0)
            ->and(RecipeLine::count())->toBe(0)
            ->and(legacyRecipe($this->product))->toBe([$this->materialA->id => 100.0]);
    })->with([
        'empty' => [fn () => [], 'at least one ingredient'],
        'duplicate item' => [fn () => recipeOf([[test()->materialA, 50], [test()->materialA, 50]]), 'more than once'],
        'under 100 %' => [fn () => recipeOf([[test()->materialA, 60], [test()->materialB, 39]]), 'must sum to 100 %, got 99.000 %'],
        'over 100 %' => [fn () => recipeOf([[test()->materialA, 60], [test()->materialB, 41]]), 'must sum to 100 %, got 101.000 %'],
        'zero share' => [fn () => recipeOf([[test()->materialA, 100], [test()->materialB, 0]]), 'must be above 0'],
        'share above 100 %' => [fn () => recipeOf([[test()->materialA, 120], [test()->materialB, -20]]), 'at most 100 %'],
        'unknown item' => [fn () => [new RecipeLineInput(999999, 100)], 'does not exist'],
        'non-herb item' => [fn () => [new RecipeLineInput(Item::createFinishedGood()->id, 100)], 'is not a raw material'],
    ]);

    it('accepts rounding noise within a hundredth of a percent', function () {
        expect(publishRecipe($this->product, [[$this->materialA, 66.67], [$this->materialB, 33.335]])->version)->toBe(1);
    });
});

describe('immutability', function () {
    beforeEach(function () {
        $this->version = publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);
    });

    it('refuses to change or delete a recipe line', function () {
        $line = $this->version->lines->first();

        expect(fn () => $line->update(['percentage' => 10]))->toThrow(LogicException::class, 'Recipe lines are immutable.')
            ->and(fn () => $line->delete())->toThrow(LogicException::class, 'Recipe lines are immutable.');
    });

    it('refuses to delete a recipe version', function () {
        expect(fn () => $this->version->delete())
            ->toThrow(LogicException::class, 'Recipe versions are immutable and cannot be deleted.');
    });

    it('refuses to change anything but the superseded time', function () {
        expect(fn () => $this->version->update(['note' => 'umgeschrieben']))->toThrow(LogicException::class)
            ->and(fn () => $this->version->update(['version' => 7]))->toThrow(LogicException::class)
            ->and(fn () => $this->version->update(['valid_from' => now()->subYear()]))->toThrow(LogicException::class);
    });

    it('can be superseded once and never again', function () {
        $this->version->update(['superseded_at' => now()]);

        expect(fn () => $this->version->update(['superseded_at' => now()->addDay()]))
            ->toThrow(LogicException::class, 'cannot be changed again');
    });
});

describe('set-product-recipe tool', function () {
    it('publishes a new version as the calling user', function () {
        publishRecipe($this->product, [[$this->materialA, 100]]);

        KisServer::actingAs(operatorUser())->tool(SetProductRecipeTool::class, [
            'product' => 'Blend A',
            'recipe' => [
                ['herb' => 'Material A', 'percentage' => 70],
                ['herb' => 'Material B', 'percentage' => 30],
            ],
        ])->assertOk()->assertSee('is version 2 with 2 Zutaten');

        $active = $this->product->fresh()->activeRecipeVersion;

        expect($active->version)->toBe(2)
            ->and($active->created_by)->toBe(operatorUser()->id)
            ->and(legacyRecipe($this->product))->toBe([$this->materialA->id => 70.0, $this->materialB->id => 30.0]);
    });

    it('errors on a recipe that does not sum to 100', function () {
        KisServer::tool(SetProductRecipeTool::class, [
            'product' => 'Blend A',
            'recipe' => [
                ['herb' => 'Material A', 'percentage' => 30],
                ['herb' => 'Material B', 'percentage' => 40],
            ],
        ])->assertHasErrors(['Recipe shares must sum to 100 %, got 70.000 %.']);

        expect(RecipeVersion::count())->toBe(0);
    });
});

describe('product form', function () {
    beforeEach(function () {
        $this->actingAs(operatorUser());
    });

    it('publishes version 1 when a product is created with a recipe', function () {
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Blend B',
                'product_type_id' => $this->type->id,
                'variants' => [],
                'recipeIngredients' => [
                    ['herb_id' => $this->materialA->id, 'percentage' => 70],
                    ['herb_id' => $this->materialB->id, 'percentage' => 30],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::where('name', 'Blend B')->firstOrFail();

        expect($product->activeRecipeVersion->version)->toBe(1)
            ->and($product->activeRecipeVersion->created_by)->toBe(operatorUser()->id)
            ->and(legacyRecipe($product))->toBe([$this->materialA->id => 70.0, $this->materialB->id => 30.0]);
    });

    it('creates a product without a recipe and publishes nothing', function () {
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Ohne Rezept',
                'product_type_id' => $this->type->id,
                'variants' => [],
                'recipeIngredients' => [],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Product::where('name', 'Ohne Rezept')->exists())->toBeTrue()
            ->and(RecipeVersion::count())->toBe(0);
    });

    it('loads the active version into the form', function () {
        publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);

        $state = Livewire::test(EditProduct::class, ['record' => $this->product->id])->get('data.recipeIngredients');

        expect(array_values($state))->toEqual([
            ['herb_id' => $this->materialA->id, 'percentage' => 60.0],
            ['herb_id' => $this->materialB->id, 'percentage' => 40.0],
        ]);
    });

    it('falls back to the legacy pivot for a product never published', function () {
        $this->product->herbs()->attach($this->materialC->id, ['percentage' => 100]);

        $state = Livewire::test(EditProduct::class, ['record' => $this->product->id])->get('data.recipeIngredients');

        expect(array_values($state))->toEqual([['herb_id' => $this->materialC->id, 'percentage' => 100.0]]);
    });

    it('publishes a new version when the recipe lines change', function () {
        publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);

        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->fillForm(['recipeIngredients' => [
                ['herb_id' => $this->materialA->id, 'percentage' => 50],
                ['herb_id' => $this->materialC->id, 'percentage' => 50],
            ]])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->product->fresh()->activeRecipeVersion->version)->toBe(2)
            ->and(legacyRecipe($this->product))->toBe([$this->materialA->id => 50.0, $this->materialC->id => 50.0]);
    });

    it('keeps the version when only the name changes', function () {
        $version = publishRecipe($this->product, [[$this->materialA, 60], [$this->materialB, 40]]);

        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->fillForm(['name' => 'Blend A Neu'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->product->fresh()->name)->toBe('Blend A Neu')
            ->and(RecipeVersion::count())->toBe(1)
            ->and($this->product->fresh()->activeRecipeVersion->is($version))->toBeTrue();
    });

    it('rejects a recipe that does not sum to 100', function () {
        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->fillForm(['recipeIngredients' => [
                ['herb_id' => $this->materialA->id, 'percentage' => 50],
                ['herb_id' => $this->materialB->id, 'percentage' => 40],
            ]])
            ->call('save')
            ->assertHasFormErrors(['recipeIngredients']);

        expect(RecipeVersion::count())->toBe(0);
    });

    it('refuses to empty a published recipe', function () {
        publishRecipe($this->product, [[$this->materialA, 100]]);

        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->fillForm(['recipeIngredients' => []])
            ->call('save')
            ->assertHasFormErrors(['recipeIngredients']);

        expect(legacyRecipe($this->product))->toBe([$this->materialA->id => 100.0]);
    });

    it('offers delete only for an empty draft', function () {
        $draft = Product::create(['name' => 'Entwurf', 'product_type_id' => $this->type->id]);
        Livewire::test(EditProduct::class, ['record' => $draft->id])
            ->assertActionVisible('delete')
            ->callAction('delete');

        expect(Product::whereKey($draft->id)->exists())->toBeFalse();
    });

    it('hides delete for a product with a published recipe', function () {
        publishRecipe($this->product, [[$this->materialA, 100]]);

        Livewire::test(EditProduct::class, ['record' => $this->product->id])
            ->assertActionHidden('delete');
    });

    it('hides delete for a product with variants', function () {
        productVariant('Mit Variante', [$this->materialA->id => 100]);
        $product = Product::where('name', 'Mit Variante')->firstOrFail();

        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->assertActionHidden('delete');
    });
});

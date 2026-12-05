<?php

namespace App\Mcp\Tools;

use App\Domain\Catalog\Actions\PublishRecipeVersion;
use App\Domain\Catalog\DTOs\RecipeLineInput;
use App\Mcp\Concerns\ResolvesEntities;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Replace a product\'s entire recipe with the given materials and percentages. Every material must already exist and the percentages must sum to 100. Publishes a new recipe version; an unchanged recipe keeps the current version.')]
class SetProductRecipeTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'product' => 'required|string',
            'recipe' => 'required|array|min:1',
            'recipe.*.item' => 'required|string',
            'recipe.*.percentage' => 'required|numeric|min:0|max:100',
        ], [
            'product.required' => 'Provide the product (name or id).',
            'recipe.required' => 'Provide the recipe as a list of {item, percentage}.',
        ]);

        $product = $this->resolveProduct($validated['product']);
        if ($product === null) {
            return Response::error("No product found matching \"{$validated['product']}\".");
        }

        $lines = [];
        foreach ($validated['recipe'] as $i => $row) {
            $item = $this->resolveItem($row['item']);
            if ($item === null) {
                return Response::error('Recipe row '.($i + 1).": no material found matching \"{$row['item']}\".");
            }
            $lines[] = new RecipeLineInput($item->id, $row['percentage']);
        }

        $actor = $request->user();

        try {
            $version = app(PublishRecipeVersion::class)->execute(
                $product,
                $lines,
                $actor instanceof User ? $actor : null,
            );
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        return Response::text(
            "Recipe for \"{$product->name}\" is version {$version->version} with ".count($lines).' Zutaten (Summe 100%).'
        );
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product' => $schema->string()->description('Product name or numeric id.')->required(),
            'recipe' => $schema->array()->description('The full new recipe: list of {item (material name/id), percentage (0–100)}.')->required(),
        ];
    }
}

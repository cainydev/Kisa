<?php

namespace App\Mcp\Tools;

use App\Domain\Catalog\Models\Item;
use App\Mcp\Concerns\ResolvesEntities;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
#[Description('Create a new raw material (Rohstoff), optionally with its default supplier. Fails clearly if the supplier cannot be found or a material of that name exists.')]
class CreateItemTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'full_name' => 'nullable|string|max:255',
            'supplier' => 'nullable|string',
        ], [
            'name.required' => 'Provide a short material name.',
        ]);

        if (Item::query()->rawMaterials()->whereRaw('LOWER(name) = ?', [mb_strtolower($validated['name'])])->exists()) {
            return Response::error("A material named \"{$validated['name']}\" already exists.");
        }

        $supplier = null;

        if (filled($validated['supplier'] ?? null)) {
            $supplier = $this->resolveSupplier($validated['supplier']);

            if ($supplier === null) {
                return Response::error("No supplier found matching \"{$validated['supplier']}\". Use list-suppliers to see available suppliers.");
            }
        }

        $item = Item::createRawMaterial($validated['name'], $validated['full_name'] ?? $validated['name'], $supplier?->id);

        return Response::text(
            "Created material #{$item->id} \"{$item->name}\" (Vollname: {$item->full_name})"
            .($supplier !== null ? ", Lieferant: {$supplier->shortname}" : ', ohne Lieferant').'.'
        );
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Short material name.')->required(),
            'full_name' => $schema->string()->description('Full descriptive name. Defaults to the short name.'),
            'supplier' => $schema->string()->description('Default supplier shortname, company, or id (optional).'),
        ];
    }
}

<?php

namespace App\Mcp\Tools;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Models\Item;
use App\Mcp\Concerns\ResolvesEntities;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
#[Description('Create a new raw material (Rohstoff, weighed in grams per lot and container — the default) or packaging item (type "packaging": counted in pieces as one pooled stock, e.g. pouches or labels), optionally with its default supplier. Fails clearly if the supplier cannot be found or an item of that name and type exists.')]
class CreateItemTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'full_name' => 'nullable|string|max:255',
            'supplier' => 'nullable|string',
            'type' => 'nullable|in:raw_material,packaging',
        ], [
            'type.in' => 'type must be raw_material or packaging.',
            'name.required' => 'Provide a short material name.',
        ]);

        $type = ItemType::from($validated['type'] ?? ItemType::RawMaterial->value);

        if (Item::query()->where('type', $type->value)->whereRaw('LOWER(name) = ?', [mb_strtolower($validated['name'])])->exists()) {
            return Response::error(($type === ItemType::Packaging ? 'A packaging item' : 'A material')." named \"{$validated['name']}\" already exists.");
        }

        $supplier = null;

        if (filled($validated['supplier'] ?? null)) {
            $supplier = $this->resolveSupplier($validated['supplier']);

            if ($supplier === null) {
                return Response::error("No supplier found matching \"{$validated['supplier']}\". Use list-suppliers to see available suppliers.");
            }
        }

        $item = $type === ItemType::Packaging
            ? Item::createPackaging($validated['name'], $validated['full_name'] ?? $validated['name'], $supplier?->id)
            : Item::createRawMaterial($validated['name'], $validated['full_name'] ?? $validated['name'], $supplier?->id);

        return Response::text(
            'Created '.($type === ItemType::Packaging ? 'packaging item' : 'material')." #{$item->id} \"{$item->name}\" (Vollname: {$item->full_name}, Einheit: {$item->base_unit->symbol()})"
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
            'type' => $schema->string()->enum(['raw_material', 'packaging'])->description('raw_material (default, grams) or packaging (pieces, pooled stock).'),
        ];
    }
}

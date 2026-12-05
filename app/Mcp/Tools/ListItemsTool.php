<?php

namespace App\Mcp\Tools;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Services\StockQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List the raw materials (Rohstoffe) with their live stock from the ledger and default supplier, lowest stock first. Optionally only those below a gram threshold.')]
class ListItemsTool extends Tool
{
    public function handle(Request $request, StockQuery $stock): Response
    {
        $validated = $request->validate([
            'only_low_stock_grams' => 'nullable|numeric|min:0',
        ], [
            'only_low_stock_grams.numeric' => 'Provide a gram threshold, e.g. 1000 to list materials with less than 1 kg in stock.',
        ]);

        $threshold = $validated['only_low_stock_grams'] ?? null;

        $items = Item::query()->rawMaterials()->with('defaultSupplier')->orderBy('name')->get();
        $onHand = $stock->onHandByItem($items->modelKeys());

        $rows = $items
            ->map(fn (Item $item): array => ['item' => $item, 'stock' => $onHand->get($item->id)?->total() ?? 0.0])
            ->when($threshold !== null, fn ($rows) => $rows->filter(fn (array $row): bool => $row['stock'] < (float) $threshold))
            ->sortBy('stock')
            ->values();

        if ($rows->isEmpty()) {
            return Response::text($threshold !== null
                ? "No materials are below {$threshold}g in stock."
                : 'No materials found.');
        }

        $lines = $rows->map(fn (array $row): string => "• #{$row['item']->id} {$row['item']->name} — ".Number::kilos($row['stock'])
            .' (Lieferant: '.($row['item']->defaultSupplier?->shortname ?? '—').')')->implode("\n");

        $header = $threshold !== null
            ? "Materials below {$threshold}g in stock ({$rows->count()}):"
            : "Materials ({$rows->count()}):";

        return Response::text("{$header}\n{$lines}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'only_low_stock_grams' => $schema->number()
                ->description('If set, only list materials whose current stock is below this many grams (e.g. 1000 for under 1 kg).'),
        ];
    }
}

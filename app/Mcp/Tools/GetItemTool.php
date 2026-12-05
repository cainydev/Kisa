<?php

namespace App\Mcp\Tools;

use App\Domain\Catalog\Models\RecipeLine;
use App\Domain\Reporting\Models\ItemForecast;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Mcp\Concerns\ResolvesEntities;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Get one raw material (Rohstoff) in detail: live stock (and how much of it is in quarantine), estimated depletion date, which products use it in their recipe in force, and its open containers.')]
class GetItemTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request, StockQuery $stock): Response
    {
        $validated = $request->validate([
            'item' => 'required|string',
        ], [
            'item.required' => 'Provide a material name or its numeric id.',
        ]);

        $item = $this->resolveItem($validated['item']);

        if ($item === null) {
            return Response::error("No material found matching \"{$validated['item']}\". Use list-items to see the materials.");
        }

        $item->load('defaultSupplier');
        $live = $stock->onHandByItem([$item->id])->first();
        $depletion = ItemForecast::forItems([$item->id])->first()?->depletionDateFor($live->total())?->format('d.m.Y') ?? 'unbekannt';

        $products = RecipeLine::query()
            ->where('item_id', $item->id)
            ->whereHas('recipeVersion', fn ($version) => $version->whereNull('superseded_at'))
            ->with('recipeVersion.product')
            ->get()
            ->map(fn (RecipeLine $line): string => "  • {$line->recipeVersion->product?->name} ({$line->percentage}%)")
            ->implode("\n");

        $containers = StockContainer::query()->where('item_id', $item->id)->open()->with('delivery.supplier')->orderBy('bestbefore')->limit(10)->get();
        $remaining = $stock->onHandByContainer($containers->modelKeys());

        $containerLines = $containers
            ->map(fn (StockContainer $container): string => "  • #{$container->id} Charge {$container->charge}: "
                .Number::kilos($remaining->get($container->id, 0.0)).' übrig (von '.($container->delivery?->supplier?->shortname ?? '—').')')
            ->implode("\n");

        $text = "Material #{$item->id}: {$item->name}\n"
            .'Vollname: '.($item->full_name ?? '—')."\n"
            .'Lieferant: '.($item->defaultSupplier?->shortname ?? '—')."\n"
            .'Aktueller Bestand: '.Number::kilos($live->total()).($live->quarantined > 0 ? ' (davon '.Number::kilos($live->quarantined).' in Quarantäne)' : '')."\n"
            ."Voraussichtlich erschöpft: {$depletion}\n\n"
            ."Verwendet in Produkten:\n".($products ?: '  (keine)')."\n\n"
            ."Offene Gebinde:\n".($containerLines ?: '  (keine)');

        return Response::text($text);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'item' => $schema->string()->description('Material name, full name, or numeric item id.')->required(),
        ];
    }
}

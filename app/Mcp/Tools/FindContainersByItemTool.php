<?php

namespace App\Mcp\Tools;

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
#[Description('List the containers (Gebinde) of a raw material with their id, live remaining amount, when they were last drawn for production, delivery and supplier. Open containers only by default — set include_closed to also list emptied and discarded ones. Use this to decide which containers to close, then close-containers with their ids.')]
class FindContainersByItemTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request, StockQuery $stock): Response
    {
        $validated = $request->validate([
            'item' => 'required|string',
            'include_closed' => 'nullable|boolean',
        ], [
            'item.required' => 'Provide a material name or id.',
        ]);

        $item = $this->resolveItem($validated['item']);

        if ($item === null) {
            return Response::error("No material found matching \"{$validated['item']}\". Use list-items to see the materials.");
        }

        $includeClosed = (bool) ($validated['include_closed'] ?? false);

        $containers = StockContainer::query()->where('item_id', $item->id)
            ->when(! $includeClosed, fn ($query) => $query->open())
            ->with('delivery.supplier')
            ->orderBy('bestbefore')
            ->get();

        if ($containers->isEmpty()) {
            return Response::error('No'.($includeClosed ? '' : ' open')." containers found for \"{$item->name}\".");
        }

        $remaining = $stock->onHandByContainer($containers->modelKeys());
        $lastIssued = $stock->lastIssuedAtByContainer($containers->modelKeys());

        $lines = $containers->map(fn (StockContainer $container): string => "• Gebinde #{$container->id} Charge {$container->charge}: "
            .Number::kilos($remaining->get($container->id, 0.0)).'/'.Number::kilos($container->initialGrams()).' übrig'
            .($container->isOpen() ? '' : ' — '.mb_strtoupper($container->status->label()))."\n"
            .'    zuletzt verwendet: '.($lastIssued->get($container->id)?->format('d.m.Y') ?? 'nie')
            .', Lieferant: '.($container->delivery?->supplier?->shortname ?? '—'))
            ->implode("\n");

        return Response::text("Containers of {$item->name} ({$containers->count()}):\n{$lines}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'item' => $schema->string()->description('Material name (exact or partial) or numeric item id.')->required(),
            'include_closed' => $schema->boolean()->description('Also list emptied and discarded containers. Defaults to false.'),
        ];
    }
}

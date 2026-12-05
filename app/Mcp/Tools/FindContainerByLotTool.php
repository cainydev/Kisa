<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Find containers (Gebinde) by their lot number (Charge, exact or partial): material, live remaining amount, status, lot status, delivery, supplier and frozen control body. Matching containers across deliveries are all returned.')]
class FindContainerByLotTool extends Tool
{
    public function handle(Request $request, StockQuery $stock): Response
    {
        $validated = $request->validate([
            'charge' => 'required|string',
        ], [
            'charge.required' => 'Provide a lot number to look up.',
        ]);

        $containers = StockContainer::query()
            ->with(['item', 'lot', 'delivery.supplier'])
            ->where('charge', 'like', '%'.$validated['charge'].'%')
            ->orderBy('id')
            ->get();

        if ($containers->isEmpty()) {
            return Response::error("No container found with a lot number matching \"{$validated['charge']}\".");
        }

        $remaining = $stock->onHandByContainer($containers->modelKeys());

        $lines = $containers->map(fn (StockContainer $container): string => "• Gebinde #{$container->id} Charge {$container->charge}: {$container->item?->name} — "
            .Number::kilos($remaining->get($container->id, 0.0)).'/'.Number::kilos($container->initialGrams())." übrig ({$container->status->label()}, Charge {$container->lot?->status->value})\n"
            .'    Lieferung #'.($container->delivery?->id ?? '—').' von '.($container->delivery?->supplier?->shortname ?? '—')
            .' am '.($container->delivery?->delivered_date?->format('d.m.Y') ?? '—')
            .', Kontrollstelle: '.($container->delivery?->frozenOekoCode() ?? 'kein Zertifikat'))
            ->implode("\n");

        return Response::text("Containers matching lot \"{$validated['charge']}\" ({$containers->count()}):\n{$lines}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'charge' => $schema->string()->description('Lot number (exact or partial).')->required(),
        ];
    }
}

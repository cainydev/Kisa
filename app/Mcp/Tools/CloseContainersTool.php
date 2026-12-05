<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\CloseEmptyContainer;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Close (entsorgen) one or more containers by their numeric ids, in one call: whatever the ledger still holds for each is booked as lost and the container is closed. Unknown ids and already closed containers are reported and skipped rather than failing the whole call. Look containers up first with find-containers-by-item or find-container-by-lot.')]
class CloseContainersTool extends Tool
{
    public function handle(Request $request, StockQuery $stock): Response
    {
        $validated = $request->validate([
            'container_ids' => 'required|array|min:1',
            'container_ids.*' => 'integer',
        ], [
            'container_ids.required' => 'Provide one or more numeric container ids to close.',
        ]);

        $ids = array_values(array_unique($validated['container_ids']));
        $containers = StockContainer::query()->with('item')->whereKey($ids)->get()->keyBy('id');
        $remaining = $stock->onHandByContainer($containers->keys());
        $lastIssued = $stock->lastIssuedAtByContainer($containers->keys());
        $actor = $request->user() instanceof User ? $request->user() : null;

        $closed = [];
        $skipped = [];

        foreach ($ids as $id) {
            $container = $containers->get($id);

            if ($container === null) {
                $skipped[] = "#{$id}: nicht gefunden";

                continue;
            }

            if (! $container->isOpen()) {
                $skipped[] = "#{$id} (Charge {$container->charge}): bereits {$container->status->label()}";

                continue;
            }

            app(CloseEmptyContainer::class)->execute($container, StockMovementReason::Discard, actor: $actor, actorSource: ActorSource::Mcp);

            $closed[] = "#{$id} Charge {$container->charge} ({$container->item?->name}): ".Number::kilos($remaining->get($id, 0.0))
                .' entsorgt, zuletzt verwendet '.($lastIssued->get($id)?->format('d.m.Y') ?? 'nie');
        }

        $parts = array_filter([
            $closed !== [] ? 'Entsorgt ('.count($closed)."):\n• ".implode("\n• ", $closed) : null,
            $skipped !== [] ? 'Übersprungen ('.count($skipped)."):\n• ".implode("\n• ", $skipped) : null,
        ]);

        return $closed === []
            ? Response::error(implode("\n\n", $parts) ?: 'Keine Gebinde entsorgt.')
            : Response::text(implode("\n\n", $parts));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'container_ids' => $schema->array()
                ->items($schema->integer())
                ->description('Numeric ids of the containers to close, e.g. [12, 15, 18].')
                ->required(),
        ];
    }
}

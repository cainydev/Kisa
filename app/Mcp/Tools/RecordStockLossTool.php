<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\RecordStockLoss;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Services\StockQuery;
use App\Mcp\Concerns\ResolvesEntities;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
#[Description('Book a partial loss (Verlust) on one open container, by container_id or charge (plus item when ambiguous): spilled, sampled, dried out, expired or discarded grams. The container stays open; use close-containers to discard it entirely.')]
class RecordStockLossTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request, RecordStockLoss $recordLoss, StockQuery $stock): Response
    {
        $reasons = array_map(fn (StockMovementReason $reason): string => $reason->value, RecordStockLoss::REASONS);

        $validated = $request->validate([
            'container_id' => 'nullable|integer',
            'charge' => 'nullable|string',
            'item' => 'nullable|string',
            'grams' => 'required|numeric|gt:0',
            'reason' => ['required', Rule::in($reasons)],
            'note' => 'nullable|string|max:1000',
        ], [
            'grams.gt' => 'grams must be more than 0.',
            'reason.in' => 'reason must be one of: '.implode(', ', $reasons).'.',
        ]);

        try {
            $itemId = null;

            if (filled($validated['item'] ?? null)) {
                $itemId = $this->resolveItem($validated['item'])?->id
                    ?? throw new DomainException("Kein Rohstoff passend zu „{$validated['item']}“.");
            }

            $container = $this->resolveContainers($validated, $itemId)->first();

            $document = $recordLoss->execute(
                $container,
                (string) $validated['grams'],
                StockMovementReason::from($validated['reason']),
                actor: $request->user() instanceof User ? $request->user() : null,
                actorSource: ActorSource::Mcp,
                note: $validated['note'] ?? null,
            );
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        $left = $stock->onHandByContainer([$container->id])->get($container->id, 0.0);

        return Response::text("Verlust gebucht (Beleg {$document->document_number}): Gebinde #{$container->id} {$container->label()}, "
            .Number::format((float) $validated['grams'], maxPrecision: 3, locale: 'de').' g '.StockMovementReason::from($validated['reason'])->label()
            .'. Verbleibend: '.Number::format($left, maxPrecision: 1, locale: 'de').' g.');
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'container_id' => $schema->integer()->description('Numeric container id.'),
            'charge' => $schema->string()->description('Supplier lot number, when no container_id is given.'),
            'item' => $schema->string()->description('Raw material name, to disambiguate a lot number.'),
            'grams' => $schema->number()->description('Grams lost.')->required(),
            'reason' => $schema->string()
                ->enum(array_map(fn (StockMovementReason $reason): string => $reason->value, RecordStockLoss::REASONS))
                ->description('Why the stock was lost.')
                ->required(),
            'note' => $schema->string()->description('Optional note.'),
        ];
    }
}

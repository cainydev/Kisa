<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\PostStocktake;
use App\Domain\Stock\DTOs\StocktakeLine;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Mcp\Concerns\ResolvesEntities;
use App\Models\User;
use App\Support\Weight;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
#[Description('Count one or more containers in a single call (voice stocktake): each adjustment names a container by container_id or charge (plus item when a lot number is ambiguous) and the counted grams. Every difference is booked as a correction; a count of 0 closes the container. All counts are booked together or not at all. Reports old weight, counted weight and the signed difference per container.')]
class AdjustContainerStockTool extends Tool
{
    use ResolvesEntities;

    public const REASONS = [
        StockMovementReason::Stocktake,
        StockMovementReason::InventoryCount,
        StockMovementReason::FillVariance,
        StockMovementReason::Moisture,
        StockMovementReason::Spillage,
        StockMovementReason::Sample,
        StockMovementReason::Expired,
    ];

    public function handle(Request $request, PostStocktake $stocktake): Response
    {
        $validated = $request->validate([
            'adjustments' => 'required|array|min:1|max:100',
            'adjustments.*.container_id' => 'nullable|integer',
            'adjustments.*.charge' => 'nullable|string',
            'adjustments.*.item' => 'nullable|string',
            'adjustments.*.counted_grams' => 'required|numeric|min:0',
            'reason' => ['nullable', Rule::in(array_map(fn (StockMovementReason $reason): string => $reason->value, self::REASONS))],
            'note' => 'nullable|string|max:1000',
        ], [
            'adjustments.required' => 'Provide at least one adjustment: {container_id or charge, counted_grams}.',
            'adjustments.*.counted_grams.required' => 'Every adjustment needs counted_grams (0 closes the container).',
            'reason.in' => 'reason must be one of: '.implode(', ', array_map(fn (StockMovementReason $reason): string => $reason->value, self::REASONS)).'.',
        ]);

        try {
            $counts = [];

            foreach ($validated['adjustments'] as $index => $adjustment) {
                $itemId = null;

                if (filled($adjustment['item'] ?? null)) {
                    $itemId = $this->resolveItem($adjustment['item'])?->id
                        ?? throw new DomainException("Kein Rohstoff passend zu „{$adjustment['item']}“.");
                }

                $container = $this->resolveContainers($adjustment, $itemId)->first();

                if (array_key_exists($container->id, $counts)) {
                    throw new DomainException("Gebinde #{$container->id} ist mehrfach angegeben (Position ".($index + 1).').');
                }

                $counts[$container->id] = $adjustment['counted_grams'];
            }

            $lines = $stocktake->execute(
                $counts,
                reason: StockMovementReason::from($validated['reason'] ?? StockMovementReason::Stocktake->value),
                actor: $request->user() instanceof User ? $request->user() : null,
                actorSource: ActorSource::Mcp,
                note: $validated['note'] ?? 'Inventur '.now()->format('d.m.Y'),
            );
        } catch (DomainException $e) {
            return Response::error($e->getMessage().' Nichts wurde gebucht.');
        }

        $report = collect($lines)->map(fn (StocktakeLine $line): string => "• Gebinde #{$line->containerId} {$line->label}: "
            .Weight::exact($line->expected).' → '.Weight::exact($line->counted).' ('
            .($line->delta() === 0 ? '±0 g' : ($line->delta() > 0 ? '+' : '−').Weight::exact(abs($line->delta()))).')'
            .($line->closed ? ' — geschlossen' : '')
            .($line->document !== null ? " · Beleg {$line->document->document_number}" : ($line->changed() ? '' : ' · unverändert')))
            ->implode("\n");

        $changed = collect($lines)->filter(fn (StocktakeLine $line): bool => $line->changed())->count();
        $net = collect($lines)->sum(fn (StocktakeLine $line): int => $line->delta());

        return Response::text("Inventur gebucht: {$changed} von ".count($lines).' Gebinden angepasst, Differenz gesamt '
            .($net === 0 ? '±0 g' : ($net > 0 ? '+' : '−').Weight::exact(abs($net))).".\n{$report}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'adjustments' => $schema->array()
                ->items($schema->object([
                    'container_id' => $schema->integer()->description('Numeric container id.'),
                    'charge' => $schema->string()->description('Supplier lot number, when no container_id is given.'),
                    'item' => $schema->string()->description('Raw material name, to disambiguate a lot number.'),
                    'counted_grams' => $schema->number()->description('Counted grams in the container; 0 closes it.')->required(),
                ]))
                ->description('One entry per counted container.')
                ->required(),
            'reason' => $schema->string()
                ->enum(array_map(fn (StockMovementReason $reason): string => $reason->value, self::REASONS))
                ->description('Why the stock differs; default "stocktake".'),
            'note' => $schema->string()->description('Note for the ledger; default "Inventur <date>".'),
        ];
    }
}

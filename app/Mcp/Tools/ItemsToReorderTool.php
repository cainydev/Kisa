<?php

namespace App\Mcp\Tools;

use App\Services\Stats\DepletionForecast;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Analysis: which raw materials should be reordered soon, i.e. whose live stock — after what open, not yet produced orders still need — is projected to run out within the given number of days (default 30) at the usage rate. Ordered most urgent first.')]
class ItemsToReorderTool extends Tool
{
    public function handle(Request $request, DepletionForecast $forecast): Response
    {
        $validated = $request->validate([
            'within_days' => 'nullable|integer|min:1|max:3650',
        ], [
            'within_days.integer' => 'Provide a whole number of days, e.g. 30.',
        ]);

        $withinDays = (int) ($validated['within_days'] ?? 30);
        $rows = $forecast->materials($withinDays);

        if ($rows->isEmpty()) {
            return Response::text("No materials are projected to run out within {$withinDays} days.");
        }

        $lines = $rows->map(function (array $row): string {
            $days = (int) now()->diffInDays($row['depletion'], false);
            $reserved = $row['reserved'] > 0
                ? ' (davon '.Number::kilos($row['reserved']).' für offene, noch nicht abgefüllte Bestellungen reserviert)'
                : '';

            return "• {$row['item']->name} — ".Number::kilos($row['stock'])."{$reserved}, erschöpft am {$row['depletion']->format('d.m.Y')} (in {$days} Tagen), "
                .'Lieferant: '.($row['item']->defaultSupplier?->shortname ?? '—');
        })->implode("\n");

        return Response::text("Materials to reorder within {$withinDays} days ({$rows->count()}):\n{$lines}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'within_days' => $schema->integer()->description('Horizon in days for the depletion projection (default 30).'),
        ];
    }
}

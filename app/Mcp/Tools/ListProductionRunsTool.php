<?php

namespace App\Mcp\Tools;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Models\Bottle;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List recent production runs (Abfüllungen), newest first: run id, date, operator, number of batches (Ansätze) and how many are draft, confirmed or posted. Optionally only the runs of one date. Inspect one with get-production-run.')]
class ListProductionRunsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'limit' => 'nullable|integer|min:1|max:100',
        ], [
            'date.date_format' => 'Use YYYY-MM-DD for the date.',
        ]);

        $runs = Bottle::query()
            ->with(['user:id,name', 'batches:id,bottle_id,status'])
            ->when($validated['date'] ?? null, fn ($query, string $date) => $query->whereDate('date', Carbon::parse($date)))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit((int) ($validated['limit'] ?? 20))
            ->get();

        if ($runs->isEmpty()) {
            return Response::text(isset($validated['date'])
                ? "Keine Abfüllung am {$validated['date']}."
                : 'Noch keine Abfüllungen angelegt.');
        }

        $lines = $runs->map(function (Bottle $run): string {
            $byStatus = $run->batches->countBy(fn (ProductionBatch $batch): string => $batch->status->value);
            $summary = collect([BatchStatus::Draft, BatchStatus::Confirmed, BatchStatus::InProgress, BatchStatus::Posted, BatchStatus::Reversed, BatchStatus::Cancelled])
                ->filter(fn (BatchStatus $status): bool => $byStatus->has($status->value))
                ->map(fn (BatchStatus $status): string => "{$byStatus[$status->value]} {$status->value}")
                ->implode(', ');

            return "• Run #{$run->id} — {$run->date->format('Y-m-d')}, ".($run->user?->name ?? '—')
                .", {$run->batches->count()} Ansätze".($summary !== '' ? " ({$summary})" : '');
        })->implode("\n");

        return Response::text("Abfüllungen ({$runs->count()}):\n{$lines}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Only runs on this date (YYYY-MM-DD).'),
            'limit' => $schema->integer()->description('How many runs to list (default 20, max 100).'),
        ];
    }
}

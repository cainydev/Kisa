<?php

namespace App\Mcp\Tools;

use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Mcp\Concerns\PresentsProductionBatches;
use App\Models\Bottle;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Inspect one production run (Abfüllung): every batch (Ansatz) with its status and printed lot number, its outputs (variant, SKU, size, units, Billbee upload status), the grams each material needs versus what is weighed, and the containers allocated (container id, lot, best-before, planned vs. actual grams).')]
class GetProductionRunTool extends Tool
{
    use PresentsProductionBatches;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'production_run_id' => 'required|integer',
        ], [
            'production_run_id.required' => 'Provide the production run id (see list-production-runs).',
        ]);

        $run = Bottle::with(['user:id,name', ...array_map(fn (string $relation): string => "batches.{$relation}", $this->batchRelations())])
            ->find($validated['production_run_id']);

        if ($run === null) {
            return Response::error("Keine Abfüllung mit der ID {$validated['production_run_id']}.");
        }

        $outbox = IntegrationOutbox::query()
            ->whereIn('idempotency_key', $run->batches->flatMap->outputs->map(fn (BatchOutput $output): string => IntegrationOutbox::stockPushKey($output->id)))
            ->get()
            ->keyBy('idempotency_key');

        $batches = $run->batches->map(fn (ProductionBatch $batch): string => $this->describeBatch($batch, $outbox))->implode("\n\n");

        return Response::text(
            "Abfüllung #{$run->id} vom {$run->date->format('d.m.Y')} (".($run->user?->name ?? '—').")\n\n"
            .($batches !== '' ? $batches : 'Keine Ansätze.')
        );
    }

    /**
     * @param  Collection<string, IntegrationOutbox>  $outbox
     */
    private function describeBatch(ProductionBatch $batch, Collection $outbox): string
    {
        $lines = ["Ansatz #{$batch->id} — {$batch->product?->name} — {$batch->status->value}"
            .($batch->printed_lot_number !== null ? " — Charge {$batch->printed_lot_number}" : '')];

        foreach ($batch->outputs as $output) {
            /** @var BatchOutput $output */
            $entry = $outbox->get(IntegrationOutbox::stockPushKey($output->id));
            $upload = $output->uploaded_to_external ? 'in Billbee eingelagert' : ($entry !== null ? "Billbee: {$entry->status->value}" : 'nicht hochgeladen');

            $lines[] = "  • Output #{$output->id}: Variante #{$output->variant_id} SKU ".($output->variant?->sku ?? '—')
                .", {$output->variant?->size} g × {$output->quantity} ({$upload})";
        }

        foreach ($this->materialBalance($batch) as $material) {
            $lines[] = "  ◦ {$material['name']} (item {$material['item_id']}): benötigt {$this->grams($material['required'])}, zugewiesen {$this->grams($material['allocated'])}";

            foreach ($batch->allocations->where('item_id', $material['item_id']) as $allocation) {
                /** @var BatchAllocation $allocation */
                $lines[] = "      – Gebinde #{$allocation->container_id}, Charge {$allocation->lot?->supplier_lot_number}"
                    .', MHD '.($allocation->container?->bestbefore?->format('d.m.Y') ?? '—')
                    .", geplant {$this->gramsOf($allocation->getRawOriginal('planned_quantity'))}, gewogen {$this->gramsOf($allocation->getRawOriginal('actual_quantity'))}";
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'production_run_id' => $schema->integer()->description('The production run id.')->required(),
        ];
    }
}

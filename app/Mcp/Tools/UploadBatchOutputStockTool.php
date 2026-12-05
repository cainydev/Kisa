<?php

namespace App\Mcp\Tools;

use App\Domain\Integration\Actions\QueueBillbeeStockPush;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Add the units of a posted batch (Ansatz) to the stock in Billbee: all outputs not uploaded yet, or one output by batch_output_id. Queued and sent in the background; asking twice never adds twice. Only on explicit request — completing a batch never uploads on its own.')]
class UploadBatchOutputStockTool extends Tool
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'batch_id' => 'required|integer',
            'batch_output_id' => 'nullable|integer',
        ], [
            'batch_id.required' => 'Provide the batch id.',
        ]);

        $batch = ProductionBatch::with('outputs.variant')->find($validated['batch_id']);

        if ($batch === null) {
            return Response::error("Kein Ansatz mit der ID {$validated['batch_id']}.");
        }

        $outputs = isset($validated['batch_output_id'])
            ? $batch->outputs->where('id', (int) $validated['batch_output_id'])
            : $batch->outputs->reject(fn (BatchOutput $output): bool => $output->uploaded_to_external);

        if (isset($validated['batch_output_id']) && $outputs->isEmpty()) {
            return Response::error("Output #{$validated['batch_output_id']} gehört nicht zu Ansatz #{$batch->id}.");
        }

        if ($outputs->isEmpty()) {
            return Response::text("Alle Outputs von Ansatz #{$batch->id} sind bereits in Billbee eingelagert.");
        }

        $actor = $request->user() instanceof User ? $request->user() : null;
        $lines = [];

        try {
            foreach ($outputs as $output) {
                $result = app(QueueBillbeeStockPush::class)->execute($output, $actor);
                $label = "{$output->quantity} × SKU ".($output->variant?->sku ?? '—')." (Output #{$output->id})";

                $lines[] = $result->alreadyUploaded
                    ? "• {$label}: bereits eingelagert"
                    : "• {$label}: Einlagerung {$result->entry->status->value}";
            }
        } catch (DomainException $e) {
            return Response::error(($lines !== [] ? implode("\n", $lines)."\n" : '').$e->getMessage());
        }

        return Response::text("Billbee-Einlagerung für Ansatz #{$batch->id}, Charge {$batch->printed_lot_number}:\n".implode("\n", $lines));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'batch_id' => $schema->integer()->description('The posted batch (Ansatz) id.')->required(),
            'batch_output_id' => $schema->integer()->description('Only this output; default all outputs not uploaded yet.'),
        ];
    }
}

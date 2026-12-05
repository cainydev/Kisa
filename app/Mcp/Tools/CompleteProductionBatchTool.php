<?php

namespace App\Mcp\Tools;

use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Enums\ActorSource;
use App\Mcp\Concerns\PresentsProductionBatches;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Finish a batch (Ansatz): confirms it if still a draft, books the weighed materials out of the containers, and returns the printed lot number (Charge) to put on the labels. Refuses when a material\'s weighed grams differ from the recipe by more than 0.5 g, reporting both amounts; call again with allow_variance: true to accept the difference. Does not upload stock to Billbee — use upload-batch-output-stock for that.')]
class CompleteProductionBatchTool extends Tool
{
    use PresentsProductionBatches;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'batch_id' => 'required|integer',
            'allow_variance' => 'nullable|boolean',
        ], [
            'batch_id.required' => 'Provide the batch id (see get-production-run).',
        ]);

        $batch = ProductionBatch::find($validated['batch_id']);

        if ($batch === null) {
            return Response::error("Kein Ansatz mit der ID {$validated['batch_id']}.");
        }

        $allowVariance = (bool) ($validated['allow_variance'] ?? false);
        $actor = $request->user() instanceof User ? $request->user() : null;

        try {
            $batch = DB::transaction(function () use ($batch, $allowVariance, $actor): ProductionBatch {
                if ($batch->status === BatchStatus::Draft) {
                    $batch = app(ConfirmBatch::class)->execute($batch);
                }

                $this->assertWithinTolerance($batch, $allowVariance);

                return app(PostProductionBatch::class)->execute(
                    $batch,
                    actor: $actor,
                    actorSource: ActorSource::Mcp,
                    allowVariance: $allowVariance,
                );
            });
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        $batch->load($this->batchRelations());

        $origin = $batch->is_generated_lot_number
            ? 'neu vergeben (Mischung)'
            : 'Lieferanten-Charge übernommen';

        return Response::text(
            "Ansatz #{$batch->id} {$batch->product->name} gebucht.\n"
            ."CHARGE: {$batch->printed_lot_number}\n"
            ."({$origin})\n"
            .$batch->outputs->map(fn ($output): string => "• {$output->quantity} × {$output->variant->size} g (Output #{$output->id})")->implode("\n")
            ."\n\nBestand ist noch nicht in Billbee: bei Bedarf upload-batch-output-stock aufrufen."
        );
    }

    /**
     * Report a weighing variance with the material names and both amounts.
     */
    private function assertWithinTolerance(ProductionBatch $batch, bool $allowVariance): void
    {
        if ($allowVariance) {
            return;
        }

        $batch->loadMissing($this->batchRelations());
        $variances = $this->varianceLines($batch, PostProductionBatch::TOLERANCE);

        if ($variances->isEmpty()) {
            return;
        }

        throw new DomainException(
            "Abweichung beim Wiegen (Toleranz 0,5 g), nichts gebucht:\n"
            .$variances->map(fn (array $line): string => "• {$line['name']}: Rezept {$this->grams($line['required'])}, gewogen {$this->grams($line['allocated'])}")->implode("\n")
            ."\nWenn das so stimmt, erneut mit allow_variance: true aufrufen."
        );
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'batch_id' => $schema->integer()->description('The batch (Ansatz) id.')->required(),
            'allow_variance' => $schema->boolean()->description('Accept weighed grams that differ from the recipe by more than 0.5 g (default false).'),
        ];
    }
}

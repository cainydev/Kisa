<?php

namespace App\Mcp\Tools;

use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Models\ProductionBatch;
use App\Mcp\Concerns\PresentsProductionBatches;
use App\Mcp\Concerns\ResolvesEntities;
use App\Models\Bottle;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
#[Description('Plan a production run (Abfüllung): creates the run and one draft batch (Ansatz) per product holding all requested outputs of that product, or one batch per output with separate_batches. Each output names its variant by product name + size_grams, by SKU, or by variant_id, plus the number of units. Every output is checked before anything is written. Then allocate containers with update-production-batch and finish with complete-production-batch.')]
class CreateProductionRunTool extends Tool
{
    use PresentsProductionBatches;
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'outputs' => 'required|array|min:1',
            'outputs.*.variant_id' => 'nullable|integer',
            'outputs.*.sku' => 'nullable|string',
            'outputs.*.product' => 'nullable|string',
            'outputs.*.size_grams' => 'nullable|numeric|min:0',
            'outputs.*.quantity' => 'required|integer|min:1',
            'separate_batches' => 'nullable|boolean',
            'note' => 'nullable|string|max:1000',
            'user_id' => 'nullable|integer|exists:users,id',
        ], [
            'outputs.required' => 'Provide at least one output: {product + size_grams | sku | variant_id, quantity}.',
            'outputs.*.quantity.required' => 'Each output needs a quantity (units).',
        ]);

        $userId = $validated['user_id']
            ?? ($request->user() instanceof User ? $request->user()->id : User::query()->orderBy('id')->value('id'));

        try {
            $variants = collect($validated['outputs'])->map(function (array $output, int $index): Variant {
                try {
                    return $this->resolveVariant($output);
                } catch (DomainException $e) {
                    throw new DomainException('Position '.($index + 1).': '.$e->getMessage(), previous: $e);
                }
            });

            $run = DB::transaction(function () use ($validated, $variants, $userId): Bottle {
                $run = Bottle::create([
                    'date' => isset($validated['date']) ? Carbon::parse($validated['date']) : today(),
                    'user_id' => $userId,
                    'note' => $validated['note'] ?? '',
                ]);

                $this->groups($validated['outputs'], $variants, (bool) ($validated['separate_batches'] ?? false))
                    ->each(fn (array $group) => app(CreateProductionBatch::class)->execute(
                        $run,
                        Product::findOrFail($group['product_id']),
                        $group['outputs'],
                    ));

                return $run;
            });
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        $run->load(array_map(fn (string $relation): string => "batches.{$relation}", $this->batchRelations()));

        $batches = $run->batches->map(fn (ProductionBatch $batch): string => "• Ansatz #{$batch->id} {$batch->product->name}: "
            .$batch->outputs->map(fn ($output): string => "{$output->quantity} × {$output->variant->size} g")->implode(', ')
            ."\n".$this->materialBalance($batch)->map(fn (array $line): string => "    benötigt {$line['name']}: {$this->grams($line['required'])}")->implode("\n")
        )->implode("\n");

        return Response::text("Abfüllung #{$run->id} am {$run->date->format('d.m.Y')} angelegt:\n{$batches}\n\n"
            .'Nächster Schritt: Gebinde zuweisen mit update-production-batch (allocations).');
    }

    /**
     * One batch per product (or per output), each with its outputs.
     *
     * @param  list<array<string, mixed>>  $outputs
     * @param  Collection<int, Variant>  $variants
     * @return Collection<int, array{product_id: int, outputs: list<BatchOutputInput>}>
     */
    private function groups(array $outputs, Collection $variants, bool $separate): Collection
    {
        $inputs = collect($outputs)->map(fn (array $output, int $index): array => [
            'product_id' => $variants[$index]->product_id,
            'input' => new BatchOutputInput($variants[$index]->id, (int) $output['quantity']),
        ]);

        if ($separate) {
            return $inputs->map(fn (array $row): array => ['product_id' => $row['product_id'], 'outputs' => [$row['input']]])->values();
        }

        return $inputs->groupBy('product_id')
            ->map(fn (Collection $rows, int $productId): array => ['product_id' => $productId, 'outputs' => $rows->pluck('input')->values()->all()])
            ->values();
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Run date (YYYY-MM-DD), defaults to today.'),
            'outputs' => $schema->array()
                ->description('What to produce. Each item: {product (name) + size_grams, or sku, or variant_id; quantity (units)}.')
                ->required(),
            'separate_batches' => $schema->boolean()->description('One batch per output instead of one per product (default false).'),
            'note' => $schema->string()->description('Optional note on the run.'),
            'user_id' => $schema->integer()->description('Operator user id; defaults to the signed-in user.'),
        ];
    }
}

<?php

namespace App\Mcp\Tools;

use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\UpdateBatchOutputs;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Exceptions\InsufficientStockException;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Support\Thousandths;
use App\Mcp\Concerns\PresentsProductionBatches;
use App\Mcp\Concerns\ResolvesEntities;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Change a batch (Ansatz) before it is posted. outputs replaces the units per variant (draft batches only; each {product + size_grams | sku | variant_id, quantity}). allocations assigns the containers each material is drawn from, by container_id or lot number (charge): without actual_grams the still-required grams are spread over the listed containers in order; with actual_grams that weighed amount is used, e.g. to split one material over two containers. Only released (unrestricted) stock can be allocated. Allocating a material replaces its earlier allocation. Warns about expired best-before dates and non-organic containers.')]
class UpdateProductionBatchTool extends Tool
{
    use PresentsProductionBatches;
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'batch_id' => 'required|integer',
            'outputs' => 'nullable|array|min:1',
            'outputs.*.variant_id' => 'nullable|integer',
            'outputs.*.sku' => 'nullable|string',
            'outputs.*.product' => 'nullable|string',
            'outputs.*.size_grams' => 'nullable|numeric|min:0',
            'outputs.*.quantity' => 'required_with:outputs|integer|min:1',
            'allocations' => 'nullable|array|min:1',
            'allocations.*.container_id' => 'nullable|integer',
            'allocations.*.charge' => 'nullable|string',
            'allocations.*.item' => 'nullable|string',
            'allocations.*.actual_grams' => 'nullable|numeric|gt:0',
        ], [
            'batch_id.required' => 'Provide the batch id (see get-production-run).',
        ]);

        if (! isset($validated['outputs']) && ! isset($validated['allocations'])) {
            return Response::error('Nothing to change: provide outputs and/or allocations.');
        }

        $batch = ProductionBatch::find($validated['batch_id']);

        if ($batch === null) {
            return Response::error("Kein Ansatz mit der ID {$validated['batch_id']}.");
        }

        if (! $batch->status->isMutable()) {
            return Response::error("Ansatz #{$batch->id} ist {$batch->status->getLabel()}"
                .($batch->printed_lot_number !== null ? " (Charge {$batch->printed_lot_number})" : '')
                .' und kann nicht mehr geändert werden.');
        }

        $warnings = [];

        try {
            DB::transaction(function () use ($validated, $batch, &$warnings): void {
                if (isset($validated['outputs'])) {
                    app(UpdateBatchOutputs::class)->execute($batch, collect($validated['outputs'])
                        ->map(fn (array $output): BatchOutputInput => new BatchOutputInput($this->resolveVariant($output)->id, (int) $output['quantity']))
                        ->all());
                }

                if (isset($validated['allocations'])) {
                    $warnings = $this->allocate($batch->fresh(['recipeVersion.lines', 'outputs', 'bottle']), $validated['allocations']);
                }
            });
        } catch (InsufficientStockException $e) {
            return Response::error("Gebinde #{$e->containerId} hat nur {$this->gramsOf($e->available)} frei, angefragt {$this->gramsOf($e->requested)}.");
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        $batch = ProductionBatch::with($this->batchRelations())->findOrFail($batch->id);

        $balance = $this->materialBalance($batch)->map(function (array $line): string {
            $status = $line['allocated'] === 0 ? 'offen' : (abs($line['allocated'] - $line['required']) <= 500 ? '✓' : 'Abweichung');

            return "• {$line['name']}: benötigt {$this->grams($line['required'])}, zugewiesen {$this->grams($line['allocated'])} ({$status})";
        })->implode("\n");

        $text = "Ansatz #{$batch->id} {$batch->product->name} ({$batch->status->value}) — "
            .$batch->outputs->map(fn ($output): string => "{$output->quantity} × {$output->variant->size} g")->implode(', ')
            ."\n{$balance}";

        if ($warnings !== []) {
            $text .= "\n\n⚠ Achtung:\n• ".implode("\n• ", $warnings);
        }

        return Response::text($text);
    }

    /**
     * Resolve the requested containers, work out the grams for each, and
     * assign them per material through the domain action.
     *
     * @param  list<array<string, mixed>>  $requested
     * @return list<string> compliance warnings
     */
    private function allocate(ProductionBatch $batch, array $requested): array
    {
        if ($batch->recipeVersion === null) {
            throw new DomainException("Für {$batch->product?->name} ist kein Rezept hinterlegt.");
        }

        $recipeItems = $batch->recipeVersion->lines->pluck('item_id');
        $picks = collect();

        foreach ($requested as $index => $spec) {
            $itemId = filled($spec['item'] ?? null) ? $this->materialItemId((string) $spec['item'], $index) : null;
            $explicit = filled($spec['container_id'] ?? null) || isset($spec['actual_grams']);

            foreach ($this->resolveContainers($spec, $itemId, allowMany: ! $explicit) as $container) {
                if (! $recipeItems->contains($container->item_id)) {
                    throw new DomainException("Gebinde #{$container->id} (Charge {$container->charge}) gehört zu keinem Rohstoff dieses Rezepts.");
                }

                if (! $container->lot->status->canConsume()) {
                    throw new DomainException("Charge {$container->lot->supplier_lot_number} (Gebinde #{$container->id}) ist nicht freigegeben ({$container->lot->status->value}) und kann nicht verwendet werden.");
                }

                $picks->push(['container' => $container, 'actual' => isset($spec['actual_grams']) ? Thousandths::parse((string) $spec['actual_grams']) : null]);
            }
        }

        if ($picks->pluck('container.id')->duplicates()->isNotEmpty()) {
            throw new DomainException('Jedes Gebinde darf nur einmal angegeben werden.');
        }

        $required = $batch->requiredMaterials();
        $remaining = $this->warehouseRemaining($picks->pluck('container'));

        foreach ($picks->groupBy(fn (array $pick): int => $pick['container']->item_id) as $itemId => $group) {
            app(AllocateContainersToBatch::class)->execute($batch, $itemId, $this->inputs($group, $required[$itemId] ?? 0, $remaining));
        }

        return $this->warnings($batch, $picks->pluck('container'));
    }

    /**
     * Spread the required grams over the containers in order; weighed grams
     * given explicitly are taken as they are.
     *
     * @param  Collection<int, array{container: StockContainer, actual: ?int}>  $group
     * @param  array<int, int>  $remaining
     * @return list<AllocationInput>
     */
    private function inputs(Collection $group, int $required, array $remaining): array
    {
        $open = max(0, $required - $group->sum(fn (array $pick): int => $pick['actual'] ?? 0));
        $inputs = [];

        foreach ($group as $pick) {
            $container = $pick['container'];

            if ($pick['actual'] !== null) {
                $inputs[] = new AllocationInput($container->id, Thousandths::format(min($pick['actual'], $required)), Thousandths::format($pick['actual']));

                continue;
            }

            $share = min($open, $remaining[$container->id] ?? 0);

            if ($share <= 0) {
                if ($open > 0) {
                    throw new DomainException("Gebinde #{$container->id} (Charge {$container->charge}) ist im Lager leer.");
                }

                continue;
            }

            $open -= $share;
            $inputs[] = new AllocationInput($container->id, Thousandths::format($share));
        }

        if ($inputs === []) {
            throw new DomainException('Der Bedarf ist bereits gedeckt; keines der Gebinde wird gebraucht.');
        }

        if ($open > 0) {
            throw new DomainException('Die gewählten Gebinde reichen nicht: es fehlen noch '.$this->grams($open).'. Gib ein weiteres Gebinde an.');
        }

        return $inputs;
    }

    private function materialItemId(string $material, int $index): int
    {
        return $this->resolveItem($material)?->id
            ?? throw new DomainException('Zuweisung '.($index + 1).": kein Rohstoff passend zu „{$material}“.");
    }

    /**
     * Compliance issues an operator must see, never hide: expired best-before
     * dates at the run date and non-organic containers.
     *
     * @param  Collection<int, StockContainer>  $containers
     * @return list<string>
     */
    private function warnings(ProductionBatch $batch, Collection $containers): array
    {
        $runDate = $batch->bottle->date->copy()->startOfDay();
        $warnings = [];

        foreach ($containers as $container) {
            if ($container->bestbefore !== null && $container->bestbefore->lt($runDate)) {
                $warnings[] = "Gebinde #{$container->id} (Charge {$container->charge}): MHD {$container->bestbefore->format('d.m.Y')} ist zum Abfülldatum {$runDate->format('d.m.Y')} abgelaufen.";
            }

            if (! $container->bio || ! $container->lot->is_organic) {
                $warnings[] = "Gebinde #{$container->id} (Charge {$container->charge}) ist nicht als Bio gekennzeichnet.";
            }
        }

        return $warnings;
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'batch_id' => $schema->integer()->description('The batch (Ansatz) id.')->required(),
            'outputs' => $schema->array()->description('Replace the outputs (draft only). Each item: {product + size_grams | sku | variant_id, quantity}.'),
            'allocations' => $schema->array()->description('Containers to draw from. Each item: {container_id or charge (lot number), item (optional material name to narrow a lot number), actual_grams (optional weighed amount)}.'),
        ];
    }
}

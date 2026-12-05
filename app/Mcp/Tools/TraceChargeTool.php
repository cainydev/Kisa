<?php

namespace App\Mcp\Tools;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Traceability\Services\ComplianceEvaluator;
use App\Domain\Traceability\Services\TraceabilityGraphBuilder;
use App\Support\Weight;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Traceability (Warenweg, read-only): for a lot number (Charge), report every container carrying it with its origin (delivery, supplier, frozen organic certificate) and the posted batches that consumed it, and every posted batch printed with it together with the containers it drew from. Compliance findings (certificate, inbound inspection, lot status, best-before at production, unverified lot numbers) are listed exactly as the Warenweg page shows them.')]
class TraceChargeTool extends Tool
{
    public function handle(Request $request, TraceabilityGraphBuilder $graphs, ComplianceEvaluator $compliance): Response
    {
        $validated = $request->validate([
            'charge' => 'required|string',
        ], [
            'charge.required' => 'Provide the charge number to trace.',
        ]);

        ['containers' => $containers, 'batches' => $batches] = $graphs->chargeMatches($validated['charge']);

        if ($containers->isEmpty() && $batches->isEmpty()) {
            return Response::error("No container or batch found with charge \"{$validated['charge']}\".");
        }

        $consumers = ProductionBatch::query()
            ->where('status', BatchStatus::Posted->value)
            ->whereHas('allocations', fn ($q) => $q->whereIn('container_id', $containers->modelKeys()))
            ->with(['bottle', 'product', 'outputs.variant', 'allocations.container'])
            ->get();

        $sections = $containers->map(fn (StockContainer $container): string => $this->container($container, $consumers, $compliance))
            ->merge($batches->map(fn (ProductionBatch $batch): string => $this->batch($batch, $compliance)));

        return Response::text($sections->implode("\n\n"));
    }

    /**
     * @param  Collection<int, ProductionBatch>  $consumers
     */
    private function container(StockContainer $container, Collection $consumers, ComplianceEvaluator $compliance): string
    {
        $delivery = $container->delivery;
        $supplier = $delivery?->supplier;
        $certificate = $delivery?->certificateSummary();
        $findings = [
            ...$compliance->container($container),
            ...($delivery !== null ? [...$compliance->delivery($delivery), ...$compliance->certificate($delivery)] : []),
        ];

        $usage = $consumers
            ->filter(fn (ProductionBatch $batch): bool => $batch->allocations->contains('container_id', $container->id))
            ->map(fn (ProductionBatch $batch): string => "  • {$batch->product?->name} ".$this->sizes($batch)
                .", Ansatz Charge {$batch->printed_lot_number} am ".($batch->bottle?->date?->format('d.m.Y') ?? '—')
                .', '.Weight::exact((int) round($batch->allocations->where('container_id', $container->id)->sum(fn (BatchAllocation $a): float => (float) $a->actual_quantity) * 1000)).' entnommen')
            ->implode("\n");

        return "=== Gebinde #{$container->id}, Charge {$container->charge} ===\n"
            ."HERKUNFT:\n"
            .'  Rohstoff: '.($container->item?->name ?? '—')."\n"
            .'  Lieferant: '.($supplier?->company ?? '—')." ({$supplier?->shortname})\n"
            .'  Lieferung #'.($delivery?->id ?? '—').' am '.($delivery?->delivered_date?->format('d.m.Y') ?? '—')."\n"
            .'  Kontrollstelle: '.($delivery?->frozenOekoCode() ?? 'kein Zertifikat').' (Zertifikat '.($certificate['certificate_number'] ?? '—').")\n"
            .'  Charge-Status: '.($container->lot?->status->value ?? '—')."\n\n"
            ."VERWENDUNG (gebuchte Ansätze):\n".($usage ?: '  (noch nicht verwendet)')
            .$this->findings($findings);
    }

    private function batch(ProductionBatch $batch, ComplianceEvaluator $compliance): string
    {
        $inputs = $batch->allocations
            ->map(fn (BatchAllocation $a): string => '  • '.($a->container?->item?->name ?? '—')." — Gebinde #{$a->container_id}, Charge {$a->container?->charge}, "
                .Weight::exact((int) round((float) $a->actual_quantity * 1000)))
            ->implode("\n");

        return "=== Ansatz #{$batch->id}, Charge {$batch->printed_lot_number} ===\n"
            ."  Produkt: {$batch->product?->name} ".$this->sizes($batch).', '.$batch->outputs->sum('quantity').' Stück am '.($batch->bottle?->date?->format('d.m.Y') ?? '—')."\n"
            ."ZUTATEN (Gebinde):\n".($inputs ?: '  (keine)')
            .$this->findings($compliance->batch($batch));
    }

    private function sizes(ProductionBatch $batch): string
    {
        return $batch->outputs->map(fn (BatchOutput $o): ?string => $o->variant !== null ? Weight::kilos($o->variant->size) : null)->filter()->unique()->implode('/');
    }

    /**
     * @param  list<string>  $findings
     */
    private function findings(array $findings): string
    {
        return $findings === [] ? "\n✓ Keine Auffälligkeiten." : "\n⚠ AUFFÄLLIGKEITEN:\n  • ".implode("\n  • ", array_unique($findings));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'charge' => $schema->string()->description('Exact charge number to trace.')->required(),
        ];
    }
}

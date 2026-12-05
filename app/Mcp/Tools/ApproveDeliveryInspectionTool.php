<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\ApproveDeliveryInspection;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
#[Description('Approve a delivery\'s incoming inspection (Eingangsprüfung freigeben): its lots that were waiting for inspection become usable and its quarantined containers move into the warehouse. Blocked lots stay in quarantine. Reports what was released.')]
class ApproveDeliveryInspectionTool extends Tool
{
    public function handle(Request $request, ApproveDeliveryInspection $approve): Response
    {
        $validated = $request->validate([
            'delivery_id' => 'required|integer',
            'note' => 'nullable|string|max:1000',
        ], [
            'delivery_id.required' => 'Provide the numeric delivery id (see list-deliveries or get-operational-status).',
        ]);

        $delivery = Delivery::query()->find($validated['delivery_id']);

        if ($delivery === null) {
            return Response::error("Keine Lieferung mit der ID {$validated['delivery_id']}.");
        }

        $document = $approve->execute(
            $delivery,
            $request->user() instanceof User ? $request->user() : null,
            ActorSource::Mcp,
            $validated['note'] ?? null,
        );

        if ($document === null) {
            return Response::text("Lieferung #{$delivery->id} freigegeben; nichts lag mehr in der Quarantäne.");
        }

        $released = $document->entries()
            ->with(['item', 'lot:id,supplier_lot_number'])
            ->where('quantity', '>', 0)
            ->orderBy('id')
            ->get()
            ->map(fn (StockLedgerEntry $entry): string => "• Gebinde #{$entry->container_id} {$entry->item->displayName()} · Charge {$entry->lot?->supplier_lot_number} · ".$entry->item->formatQuantity((float) $entry->quantity))
            ->implode("\n");

        return Response::text("Lieferung #{$delivery->id} freigegeben (Beleg {$document->document_number}), ins Lager umgebucht:\n{$released}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'delivery_id' => $schema->integer()->description('Numeric delivery id.')->required(),
            'note' => $schema->string()->description('Optional note for the ledger.'),
        ];
    }
}

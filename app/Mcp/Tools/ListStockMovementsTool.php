<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Enums\LocationType;
use App\Domain\Stock\Enums\StockDocumentType;
use App\Domain\Stock\Models\StockLedgerEntry;
use App\Mcp\Concerns\ResolvesEntities;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List stock ledger movements (Buchungen) at the internal locations (warehouse, quarantine), newest first: date, document number, type, reason, signed quantity, who booked it and the note. Filter by item (name or id), container_id, charge (supplier lot number), type (receipt, production_issue, loss, adjustment, transfer, reversal), from/to dates (YYYY-MM-DD) and limit (default 25, max 100).')]
class ListStockMovementsTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'item' => 'nullable|string',
            'container_id' => 'nullable|integer',
            'charge' => 'nullable|string',
            'type' => ['nullable', Rule::enum(StockDocumentType::class)],
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'limit' => 'nullable|integer|min:1|max:100',
        ], [
            'type.enum' => 'type must be one of: '.implode(', ', array_column(StockDocumentType::cases(), 'value')).'.',
            'limit.max' => 'At most 100 movements per call.',
        ]);

        $item = null;

        if (filled($validated['item'] ?? null)) {
            $item = $this->resolveStockItem($validated['item']);

            if ($item === null) {
                return Response::error("Kein Artikel passend zu „{$validated['item']}“.");
            }
        }

        $limit = (int) ($validated['limit'] ?? 25);

        $entries = StockLedgerEntry::query()
            ->with(['item', 'location', 'lot:id,supplier_lot_number', 'document.actor:id,name'])
            ->whereHas('location', fn ($location) => $location->where('type', LocationType::Internal->value))
            ->when($item !== null, fn ($query) => $query->where('item_id', $item->id))
            ->when(filled($validated['container_id'] ?? null), fn ($query) => $query->where('container_id', (int) $validated['container_id']))
            ->when(filled($validated['charge'] ?? null), fn ($query) => $query->whereHas('lot', fn ($lot) => $lot->whereRaw('LOWER(supplier_lot_number) = ?', [mb_strtolower(trim($validated['charge']))])))
            ->when(filled($validated['type'] ?? null), fn ($query) => $query->whereHas('document', fn ($document) => $document->where('type', $validated['type'])))
            ->when(filled($validated['from'] ?? null), fn ($query) => $query->where('occurred_at', '>=', CarbonImmutable::parse($validated['from'])->startOfDay()))
            ->when(filled($validated['to'] ?? null), fn ($query) => $query->where('occurred_at', '<', CarbonImmutable::parse($validated['to'])->startOfDay()->addDay()))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($entries->isEmpty()) {
            return Response::text('Keine Buchungen für diese Auswahl.');
        }

        $lines = $entries->map(fn (StockLedgerEntry $entry): string => '• '.$entry->occurred_at->format('d.m.Y H:i')
            ." {$entry->document->document_number} {$entry->document->type->label()}"
            .($entry->document->reason !== null ? " ({$entry->document->reason->label()})" : '')
            ." · {$entry->item->displayName()}"
            .($entry->lot !== null ? " · Charge {$entry->lot->supplier_lot_number}" : '')
            .($entry->container_id !== null ? " · Gebinde #{$entry->container_id}" : '')
            ." · {$entry->location->name} ".$entry->item->formatQuantity((float) $entry->quantity, signed: true)
            .' · '.($entry->document->actor?->name ?? 'System')." ({$entry->document->actor_source->label()})"
            .(filled($entry->document->note) ? " · „{$entry->document->note}“" : ''))
            ->implode("\n");

        return Response::text("Buchungen ({$entries->count()}".($entries->count() === $limit ? ", auf {$limit} begrenzt" : '')."):\n{$lines}");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'item' => $schema->string()->description('Raw material or packaging item name or id.'),
            'container_id' => $schema->integer()->description('Numeric container id.'),
            'charge' => $schema->string()->description('Supplier lot number (Charge).'),
            'type' => $schema->string()->enum(array_column(StockDocumentType::cases(), 'value'))->description('Document type.'),
            'from' => $schema->string()->description('First day, YYYY-MM-DD.'),
            'to' => $schema->string()->description('Last day, YYYY-MM-DD.'),
            'limit' => $schema->integer()->description('Maximum movements, default 25, max 100.'),
        ];
    }
}

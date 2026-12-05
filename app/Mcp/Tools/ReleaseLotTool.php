<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\ReleaseLot;
use App\Domain\Stock\Enums\ActorSource;
use App\Mcp\Concerns\ResolvesEntities;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
#[Description('Release a blocked or quarantined supplier lot (Charge freigeben) by lot_id or charge (plus item when ambiguous), with a note: it may be used again, and its quarantined stock moves back to the warehouse.')]
class ReleaseLotTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request, ReleaseLot $releaseLot): Response
    {
        $validated = $request->validate([
            'lot_id' => 'nullable|integer',
            'charge' => 'nullable|string',
            'item' => 'nullable|string',
            'note' => 'required|string|max:1000',
        ], [
            'note.required' => 'Say why the lot is released (note).',
        ]);

        try {
            $itemId = null;

            if (filled($validated['item'] ?? null)) {
                $itemId = $this->resolveItem($validated['item'])?->id
                    ?? throw new DomainException("Kein Rohstoff passend zu „{$validated['item']}“.");
            }

            $lot = $this->resolveLot($validated, $itemId);
            $document = $releaseLot->execute($lot, $validated['note'], $request->user() instanceof User ? $request->user() : null, ActorSource::Mcp);
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        return Response::text("Charge {$lot->supplier_lot_number} ({$lot->item?->name}) freigegeben"
            .($document !== null ? ", {$document->entries->where('quantity', '>', 0)->count()} Gebinde ins Lager umgebucht (Beleg {$document->document_number})." : '; nichts lag in der Quarantäne.'));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'lot_id' => $schema->integer()->description('Numeric lot id.'),
            'charge' => $schema->string()->description('Supplier lot number, when no lot_id is given.'),
            'item' => $schema->string()->description('Raw material name, to disambiguate a lot number.'),
            'note' => $schema->string()->description('Why the lot is released.')->required(),
        ];
    }
}

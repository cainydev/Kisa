<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\ReceivePooledStock;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Support\PooledStock;
use App\Domain\Stock\Support\Thousandths;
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
#[Description('Receive packaging (Zugang Verpackung): book a number of pieces of a packaging item (pouches, labels, ...) into the warehouse. Packaging is pooled stock without lots or containers.')]
class ReceivePackagingStockTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request, ReceivePooledStock $receive): Response
    {
        $validated = $request->validate([
            'item' => 'required|string',
            'quantity' => 'required|integer|min:1',
            'note' => 'nullable|string|max:1000',
        ], [
            'quantity.min' => 'quantity must be at least 1 piece.',
        ]);

        $item = $this->resolvePackaging($validated['item']);

        if ($item === null) {
            return Response::error("Kein Verpackungsartikel passend zu „{$validated['item']}“. Lege ihn mit create-item (type packaging) an.");
        }

        try {
            $document = $receive->execute(
                $item,
                (int) $validated['quantity'],
                actor: $request->user() instanceof User ? $request->user() : null,
                actorSource: ActorSource::Mcp,
                note: $validated['note'] ?? null,
            );
        } catch (DomainException $e) {
            return Response::error($e->getMessage());
        }

        return Response::text("Zugang gebucht (Beleg {$document->document_number}): {$item->formatQuantity((int) $validated['quantity'])} {$item->displayName()}. "
            .'Bestand jetzt '.$item->formatQuantity(PooledStock::onHand($item) / Thousandths::SCALE).'.');
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'item' => $schema->string()->description('Packaging item name or id.')->required(),
            'quantity' => $schema->integer()->description('Pieces received.')->required(),
            'note' => $schema->string()->description('Optional note, e.g. the delivery note number.'),
        ];
    }
}

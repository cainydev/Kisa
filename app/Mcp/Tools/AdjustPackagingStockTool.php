<?php

namespace App\Mcp\Tools;

use App\Domain\Stock\Actions\PostPooledInventoryAdjustment;
use App\Domain\Stock\Enums\ActorSource;
use App\Domain\Stock\Enums\StockMovementReason;
use App\Domain\Stock\Support\PooledStock;
use App\Domain\Stock\Support\Thousandths;
use App\Mcp\Concerns\ResolvesEntities;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
#[Description('Count packaging (Inventur Verpackung): set the warehouse stock of one or more packaging items to the counted number of pieces in a single call. Each difference is booked as a correction; matching counts change nothing. All counts are booked together or not at all.')]
class AdjustPackagingStockTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request, PostPooledInventoryAdjustment $adjust): Response
    {
        $validated = $request->validate([
            'counts' => 'required|array|min:1|max:100',
            'counts.*.item' => 'required',
            'counts.*.counted' => 'required|integer|min:0',
            'note' => 'nullable|string|max:1000',
        ], [
            'counts.required' => 'Provide at least one count: {item, counted}.',
        ]);

        $actor = $request->user() instanceof User ? $request->user() : null;
        $note = $validated['note'] ?? 'Inventur '.now()->format('d.m.Y');

        try {
            $lines = DB::transaction(function () use ($validated, $adjust, $actor, $note): array {
                $lines = [];

                foreach ($validated['counts'] as $count) {
                    $item = $this->resolvePackaging((string) $count['item'])
                        ?? throw new DomainException("Kein Verpackungsartikel passend zu „{$count['item']}“.");
                    $before = PooledStock::onHand($item, lock: true);
                    $document = $adjust->execute($item, (int) $count['counted'], StockMovementReason::Stocktake, actor: $actor, actorSource: ActorSource::Mcp, note: $note);
                    $delta = (int) $count['counted'] - $before / Thousandths::SCALE;

                    $lines[] = "• {$item->displayName()}: ".$item->formatQuantity($before / Thousandths::SCALE).' → '
                        .$item->formatQuantity((int) $count['counted']).' ('.($delta == 0 ? '±0 Stk.' : $item->formatQuantity($delta, signed: true)).')'
                        .($document !== null ? " · Beleg {$document->document_number}" : ' · unverändert');
                }

                return $lines;
            });
        } catch (DomainException $e) {
            return Response::error($e->getMessage().' Nichts wurde gebucht.');
        }

        return Response::text("Verpackung gezählt:\n".implode("\n", $lines));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'counts' => $schema->array()
                ->items($schema->object([
                    'item' => $schema->string()->description('Packaging item name or id.')->required(),
                    'counted' => $schema->integer()->description('Counted pieces.')->required(),
                ]))
                ->description('One entry per counted packaging item.')
                ->required(),
            'note' => $schema->string()->description('Note for the ledger; default "Inventur <date>".'),
        ];
    }
}

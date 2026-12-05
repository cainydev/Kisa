<?php

namespace App\Mcp\Tools;

use App\Domain\Reporting\DTOs\MassBalanceRow;
use App\Domain\Reporting\Services\MassBalanceReport;
use App\Mcp\Concerns\ResolvesEntities;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('The organic mass balance (Mengenflussrechnung) of raw materials from the ledger over an optional period: opening stock, receipts, consumption, losses, adjustments and closing stock per material, plus anomalies (more left than came in, stock appearing through corrections). Optionally narrow to one item or to materials with issues only.')]
class GetMassBalanceTool extends Tool
{
    use ResolvesEntities;

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'item' => 'nullable|string',
            'only_issues' => 'nullable|boolean',
        ], [
            'to.after_or_equal' => 'to must not be before from.',
        ]);

        $item = null;

        if (filled($validated['item'] ?? null)) {
            $item = $this->resolveItem($validated['item']);

            if ($item === null) {
                return Response::error("Kein Rohstoff passend zu „{$validated['item']}“.");
            }
        }

        $rows = MassBalanceReport::between($validated['from'] ?? null, $validated['to'] ?? null)->rows()
            ->when($item !== null, fn ($rows) => $rows->where('itemId', $item->id))
            ->when((bool) ($validated['only_issues'] ?? false), fn ($rows) => $rows->reject(fn (MassBalanceRow $row): bool => $row->plausible()))
            ->values();

        $period = ($validated['from'] ?? 'Beginn').' bis '.($validated['to'] ?? 'heute');

        if ($rows->isEmpty()) {
            return Response::text("Mengenfluss {$period}: keine passenden Rohstoffe.");
        }

        $kilos = fn (float $grams): string => Number::kilos($grams);
        $totals = MassBalanceReport::totalsFor($rows);

        $lines = $rows->map(fn (MassBalanceRow $row): string => "• {$row->name}: Anfang {$kilos($row->opening)} + Eingang {$kilos($row->receipts)}"
            ." − Verbrauch {$kilos($row->consumption)} − Verlust {$kilos($row->losses)} ± Korrektur {$kilos($row->adjustments)}"
            ." = Ende {$kilos($row->closing)}".($row->plausible() ? '' : ' ⚠ '.implode('; ', $row->anomalies())))
            ->implode("\n");

        return Response::text("Mengenfluss {$period} ({$totals['items']} Rohstoffe, {$totals['implausible']} auffällig):\n{$lines}\n\n"
            ."Summe: Anfang {$kilos($totals['opening'])}, Eingang {$kilos($totals['receipts'])}, Verbrauch {$kilos($totals['consumption'])}, "
            ."Verlust {$kilos($totals['losses'])}, Korrektur {$kilos($totals['adjustments'])}, Ende {$kilos($totals['closing'])}.");
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('First day, YYYY-MM-DD (optional).'),
            'to' => $schema->string()->description('Last day, YYYY-MM-DD (optional).'),
            'item' => $schema->string()->description('Narrow to one raw material by name or id.'),
            'only_issues' => $schema->boolean()->description('Only materials with anomalies.'),
        ];
    }
}

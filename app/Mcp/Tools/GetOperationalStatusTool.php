<?php

namespace App\Mcp\Tools;

use App\Domain\Reporting\Services\OperationalStatusReport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('The daily briefing — the same facts the dashboard shows: Billbee stock pushes that failed or need review, stock held in quarantine (deliveries awaiting inspection, blocked lots), open containers that are expired or expire within 30 days, raw materials and packaging that cannot cover open orders or run out within 14 days, and production runs with batches still to post. Start here when asked "what needs doing today?".')]
class GetOperationalStatusTool extends Tool
{
    public function handle(Request $request, OperationalStatusReport $report): Response
    {
        $status = $report->build();
        $sections = [];

        $sections[] = 'Billbee-Einlagerungen mit Problem ('.count($status->failedUploads).'):'.($status->failedUploads === []
            ? ' keine'
            : "\n".collect($status->failedUploads)->map(fn (array $upload): string => "• {$upload['status']->getLabel()}: {$upload['product']}"
                .($upload['variant'] !== null ? " ({$upload['variant']})" : '')." · {$upload['quantity']} Stk. · Ansatz #".($upload['batch_id'] ?? '—')
                .' · Abfüllung #'.($upload['bottle_id'] ?? '—').(filled($upload['error']) ? " · Fehler: {$upload['error']}" : ''))->implode("\n"));

        $quarantine = $status->quarantine;
        $sections[] = "Quarantäne: {$quarantine['containers']} Gebinde"
            .($quarantine['awaiting_inspection'] > 0
                ? ", davon {$quarantine['awaiting_inspection']} in Eingangsprüfung (Lieferungen #".implode(', #', $quarantine['delivery_ids']).')'
                : '')
            .($quarantine['blocked_lots'] > 0 ? ", {$quarantine['blocked_lots']} gesperrte Charge(n)" : '');

        $sections[] = "MHD: {$status->expiredCount()} abgelaufen, {$status->expiringSoonCount()} in ".OperationalStatusReport::EXPIRY_WARNING_DAYS.' Tagen fällig'
            .($status->expiringContainers === [] ? '' : "\n".collect($status->expiringContainers)->map(fn (array $row): string => '• Gebinde #'.$row['container_id']
                ." {$row['item']} · Charge {$row['charge']} · MHD {$row['bestbefore']->format('d.m.Y')}".($row['expired'] ? ' (abgelaufen)' : '')
                .' · '.number_format($row['remaining'], 0, ',', '.').' g')->implode("\n"));

        $sections[] = 'Kritischer Bestand ('.count($status->criticalItems).'):'.($status->criticalItems === []
            ? ' keiner'
            : "\n".collect($status->criticalItems)->map(fn (array $row): string => "• {$row['name']}: Bestand {$row['unit']->format($row['stock'])}"
                .($row['reserved'] > 0 ? ", reserviert {$row['unit']->format($row['reserved'])}" : '')
                .($row['shortfall'] > 0 ? ", fehlen {$row['unit']->format($row['shortfall'])}" : '')
                .($row['depletion'] !== null ? ', leer am '.$row['depletion']->format('d.m.Y') : ''))->implode("\n"));

        $sections[] = 'Offene Abfüllungen ('.count($status->openRuns).'):'.($status->openRuns === []
            ? ' keine'
            : "\n".collect($status->openRuns)->map(fn (array $run): string => "• #{$run['bottle_id']} vom {$run['date']->format('d.m.Y')}"
                .(filled($run['description']) ? " ({$run['description']})" : '')." · {$run['posted']} / {$run['total']} Ansätze gebucht")->implode("\n"));

        $headline = $status->hasAlerts()
            ? "Handlungsbedarf: {$status->alertCount()} offene Hinweise."
            : 'Alles im grünen Bereich — keine offenen Hinweise.';

        return Response::text($headline."\n\n".implode("\n\n", $sections));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}

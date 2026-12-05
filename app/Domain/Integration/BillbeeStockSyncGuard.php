<?php

namespace App\Domain\Integration;

use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Contracts\ExternalStockSync;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;

/**
 * Production's view of Billbee stock pushes: a batch whose units were, or
 * may have been, added to Billbee must not be reversed.
 */
class BillbeeStockSyncGuard implements ExternalStockSync
{
    public function reversalBlocker(ProductionBatch $batch): ?string
    {
        $outputs = $batch->outputs()->get();

        if ($outputs->contains(fn (BatchOutput $output): bool => $output->uploaded_to_external)) {
            return 'Ein bereits extern eingelagerter Ansatz kann nicht einfach storniert werden.';
        }

        $sent = IntegrationOutbox::query()
            ->whereIn('idempotency_key', $outputs->map(fn (BatchOutput $output): string => IntegrationOutbox::stockPushKey($output->id)))
            ->whereIn('status', [OutboxStatus::Pending->value, OutboxStatus::Processing->value, OutboxStatus::Succeeded->value, OutboxStatus::NeedsReview->value])
            ->exists();

        return $sent
            ? 'Für diesen Ansatz läuft eine Einlagerung oder sie ist ungeklärt; er kann erst danach storniert werden.'
            : null;
    }
}

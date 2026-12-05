<?php

namespace App\Domain\Integration\Actions;

use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Models\BatchOutput;
use App\Jobs\ProcessBillbeeOutboxEntry;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * A person's decision on a stock push that may or may not have arrived:
 * confirm it did, or send it again.
 */
class ResolveBillbeeOutboxEntry
{
    /**
     * The units did arrive in Billbee: record the push as delivered.
     */
    public function markSucceeded(IntegrationOutbox $entry): IntegrationOutbox
    {
        return DB::transaction(function () use ($entry): IntegrationOutbox {
            $entry = IntegrationOutbox::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($entry->status === OutboxStatus::Succeeded) {
                return $entry;
            }

            $entry->update(['status' => OutboxStatus::Succeeded, 'processed_at' => now()]);

            $output = BatchOutput::with('legacyPosition')->find($entry->payload['batch_output_id'] ?? null);
            $output?->update(['uploaded_to_external' => true]);
            $output?->legacyPosition?->updateQuietly(['uploaded' => true]);

            return $entry;
        });
    }

    /**
     * The units did not arrive: send the push again.
     *
     * @throws DomainException when the push is not failed or waiting for review
     */
    public function retryPush(IntegrationOutbox $entry): IntegrationOutbox
    {
        $entry = DB::transaction(function () use ($entry): IntegrationOutbox {
            $entry = IntegrationOutbox::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if (! in_array($entry->status, [OutboxStatus::Failed, OutboxStatus::NeedsReview], true)) {
                throw new DomainException("Eine Übertragung im Status „{$entry->status->getLabel()}“ kann nicht erneut gesendet werden.");
            }

            $entry->update(['status' => OutboxStatus::Pending, 'last_error' => null, 'available_at' => now()]);

            return $entry;
        });

        ProcessBillbeeOutboxEntry::dispatch($entry->id)->afterCommit();

        return $entry;
    }
}

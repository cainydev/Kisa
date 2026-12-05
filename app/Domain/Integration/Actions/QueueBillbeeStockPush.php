<?php

namespace App\Domain\Integration\Actions;

use App\Domain\Integration\DTOs\StockPushRequest;
use App\Domain\Integration\Enums\OutboxStatus;
use App\Domain\Integration\Models\IntegrationOutbox;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Jobs\ProcessBillbeeOutboxEntry;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Ask for a posted batch output's units to be added to the stock in Billbee.
 * Only writes an outbox entry; the queued worker sends it after the
 * transaction commits. Asking twice never sends twice.
 */
class QueueBillbeeStockPush
{
    /**
     * @throws DomainException when the batch is not posted, has no lot number, or a previous push needs review
     */
    public function execute(BatchOutput $output, ?User $actor = null): StockPushRequest
    {
        $request = DB::transaction(function () use ($output, $actor): StockPushRequest {
            $output = BatchOutput::query()->whereKey($output->id)->lockForUpdate()->with('batch')->firstOrFail();
            $entry = IntegrationOutbox::forBatchOutput($output->id);

            if ($output->uploaded_to_external) {
                return new StockPushRequest($entry, alreadyUploaded: true);
            }

            if ($output->batch->status !== BatchStatus::Posted) {
                throw new DomainException('Nur gebuchte Ansätze können eingelagert werden.');
            }

            if (blank($output->batch->printed_lot_number)) {
                throw new DomainException('Der Ansatz hat keine Charge und kann nicht eingelagert werden.');
            }

            return match ($entry?->status) {
                OutboxStatus::Succeeded => $this->confirmUploaded($output, $entry),
                OutboxStatus::Pending, OutboxStatus::Processing => new StockPushRequest($entry),
                OutboxStatus::NeedsReview => throw new DomainException(
                    'Die letzte Einlagerung ist unklar und muss erst geprüft werden, damit der Bestand nicht doppelt gebucht wird.'
                ),
                OutboxStatus::Failed => new StockPushRequest($this->requeue($entry)),
                null => new StockPushRequest(IntegrationOutbox::create([
                    'idempotency_key' => IntegrationOutbox::stockPushKey($output->id),
                    'type' => IntegrationOutbox::TYPE_BILLBEE_STOCK_PUSH,
                    'status' => OutboxStatus::Pending,
                    'payload' => [
                        'batch_output_id' => $output->id,
                        'variant_id' => $output->variant_id,
                        'quantity' => $output->quantity,
                        'lot_number' => $output->batch->printed_lot_number,
                        'requested_by' => $actor?->id,
                    ],
                    'available_at' => now(),
                ])),
            };
        });

        if ($request->entry?->status === OutboxStatus::Pending) {
            ProcessBillbeeOutboxEntry::dispatch($request->entry->id)->afterCommit();
        }

        return $request;
    }

    private function confirmUploaded(BatchOutput $output, IntegrationOutbox $entry): StockPushRequest
    {
        $output->update(['uploaded_to_external' => true]);

        return new StockPushRequest($entry, alreadyUploaded: true);
    }

    private function requeue(IntegrationOutbox $entry): IntegrationOutbox
    {
        $entry->update(['status' => OutboxStatus::Pending, 'last_error' => null, 'available_at' => now()]);

        return $entry;
    }
}

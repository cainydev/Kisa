<?php

namespace App\Services\Billbee;

use App\Domain\Integration\Actions\QueueBillbeeStockPush;
use App\Domain\Production\Models\BatchOutput;
use App\Models\BottlePosition;
use App\Models\User;
use DomainException;

/**
 * Legacy entry point for "Einlagern" on a bottle position. Hands the position's
 * batch output to the outbox, which pushes it to Billbee in the background;
 * nothing here talks to Billbee.
 */
class UploadBottlePositionStock
{
    public function __construct(private QueueBillbeeStockPush $queuePush) {}

    public function handle(BottlePosition $position, ?User $actor = null): StockUploadResult
    {
        if ($position->uploaded) {
            return new StockUploadResult(StockUploadStatus::AlreadyUploaded, 'Bereits eingelagert.');
        }

        $output = BatchOutput::query()->where('legacy_bottle_position_id', $position->id)->first();

        if ($output === null) {
            return new StockUploadResult(StockUploadStatus::Failed, 'Die Position gehört zu keinem Ansatz.');
        }

        try {
            $request = $this->queuePush->execute($output, $actor);
        } catch (DomainException $e) {
            return new StockUploadResult(StockUploadStatus::Failed, $e->getMessage());
        }

        return $request->alreadyUploaded
            ? new StockUploadResult(StockUploadStatus::AlreadyUploaded, 'Bereits eingelagert.')
            : new StockUploadResult(StockUploadStatus::Queued, 'Die Menge wird an Billbee übertragen.');
    }
}

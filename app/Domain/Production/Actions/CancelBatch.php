<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\LegacyBottlingBridge;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Abandon a batch before it was posted. Nothing was booked, so nothing needs
 * reversing; its allocations and legacy positions are removed.
 */
class CancelBatch
{
    public function __construct(private LegacyBottlingBridge $bridge) {}

    public function execute(ProductionBatch $batch, ?string $note = null): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $note): ProductionBatch {
            $batch = ProductionBatch::query()->whereKey($batch->id)->lockForUpdate()->with('outputs')->firstOrFail();

            if (! $batch->status->isMutable()) {
                throw new DomainException("Ein Ansatz im Status „{$batch->status->getLabel()}“ kann nicht abgebrochen werden.");
            }

            $batch->allocations()->get()->each->delete();

            $batch->outputs->each(function (BatchOutput $output): void {
                $positionId = $output->legacy_bottle_position_id;
                $output->update(['legacy_bottle_position_id' => null]);
                $this->bridge->deletePosition($positionId);
            });

            $batch->update([
                'status' => BatchStatus::Cancelled,
                'note' => filled($note) ? trim(($batch->note ?? '')."\n".$note) : $batch->note,
            ]);

            return $batch->fresh('outputs');
        });
    }
}

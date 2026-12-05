<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\LegacyBottlingBridge;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Fold one draft batch into another of the same product and run. Outputs of
 * the same variant are combined into one.
 */
class MergeBatches
{
    public function __construct(private LegacyBottlingBridge $bridge) {}

    public function execute(ProductionBatch $target, ProductionBatch $source): ProductionBatch
    {
        if ($target->id === $source->id) {
            throw new DomainException('Ein Ansatz kann nicht mit sich selbst zusammengeführt werden.');
        }

        return DB::transaction(function () use ($target, $source): ProductionBatch {
            [$first, $second] = $target->id < $source->id ? [$target, $source] : [$source, $target];
            $locked = ProductionBatch::query()->whereKey([$first->id, $second->id])->orderBy('id')->lockForUpdate()->with('outputs')->get()->keyBy('id');
            $target = $locked->get($target->id);
            $source = $locked->get($source->id);

            if ($target->status !== BatchStatus::Draft || $source->status !== BatchStatus::Draft) {
                throw new DomainException('Nur Entwürfe können zusammengeführt werden.');
            }

            if ($target->bottle_id !== $source->bottle_id || $target->product_id !== $source->product_id) {
                throw new DomainException('Nur Ansätze desselben Produkts in derselben Produktion können zusammengeführt werden.');
            }

            foreach ($source->outputs as $output) {
                /** @var BatchOutput $output */
                $match = $target->outputs->firstWhere('variant_id', $output->variant_id);

                if ($match === null) {
                    $output->update(['production_batch_id' => $target->id]);

                    continue;
                }

                $match->update(['quantity' => $match->quantity + $output->quantity]);
                $this->bridge->syncQuantity($match);

                $positionId = $output->legacy_bottle_position_id;
                $output->delete();
                $this->bridge->deletePosition($positionId);
            }

            $source->allocations()->get()->each->delete();
            $source->delete();

            return $target->fresh('outputs.variant');
        });
    }
}

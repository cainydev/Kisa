<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\LegacyBottlingBridge;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Replace a draft batch's outputs: quantities change in place, new variants
 * are added and missing ones removed.
 */
class UpdateBatchOutputs
{
    public function __construct(private LegacyBottlingBridge $bridge) {}

    /**
     * @param  list<BatchOutputInput>  $outputs
     */
    public function execute(ProductionBatch $batch, array $outputs): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $outputs): ProductionBatch {
            $batch = ProductionBatch::query()->whereKey($batch->id)->lockForUpdate()->with('product', 'bottle', 'outputs')->firstOrFail();

            if ($batch->status !== BatchStatus::Draft) {
                throw new DomainException('Positionen können nur in einem Entwurf geändert werden.');
            }

            $variants = BatchOutputs::validated($batch->product, $outputs);
            $wanted = collect($outputs)->groupBy('variantId')->map(fn ($inputs): int => $inputs->sum('quantity'));
            $existing = $batch->outputs->groupBy('variant_id');

            foreach ($existing as $variantId => $current) {
                /** @var BatchOutput $keep */
                $keep = $current->shift();

                foreach ($current as $duplicate) {
                    $this->remove($duplicate);
                }

                if (! $wanted->has($variantId)) {
                    $this->remove($keep);

                    continue;
                }

                $keep->update(['quantity' => $wanted->get($variantId)]);
                $this->bridge->syncQuantity($keep);
            }

            foreach ($wanted->except($existing->keys()->all()) as $variantId => $quantity) {
                BatchOutputs::add($batch, $variants->get($variantId), $quantity, $this->bridge);
            }

            return $batch->fresh(['outputs.variant']);
        });
    }

    private function remove(BatchOutput $output): void
    {
        $positionId = $output->legacy_bottle_position_id;
        $output->delete();
        $this->bridge->deletePosition($positionId);
    }
}

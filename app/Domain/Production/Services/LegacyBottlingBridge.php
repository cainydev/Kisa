<?php

namespace App\Domain\Production\Services;

use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Bottle;
use App\Models\BottlePosition;
use App\Models\Ingredient;
use App\Models\Variant;

/**
 * Keeps the legacy bottle_positions / ingredients rows in step with batches
 * so the legacy readers (traceability, mass balance, external stock upload)
 * keep working until they read batches and the ledger directly. All writes
 * are quiet: the legacy model hooks (charge generation, amount derivation)
 * must not run for batch-driven rows.
 */
class LegacyBottlingBridge
{
    public function createPosition(Bottle $bottle, Variant $variant, int $quantity): BottlePosition
    {
        return BottlePosition::query()->createQuietly([
            'bottle_id' => $bottle->id,
            'variant_id' => $variant->id,
            'count' => $quantity,
            'charge' => null,
            'uploaded' => false,
        ]);
    }

    public function syncQuantity(BatchOutput $output): void
    {
        if ($output->legacy_bottle_position_id !== null) {
            BottlePosition::whereKey($output->legacy_bottle_position_id)->first()?->updateQuietly(['count' => $output->quantity]);
        }
    }

    public function deletePosition(?int $positionId): void
    {
        if ($positionId !== null) {
            BottlePosition::query()->whereKey($positionId)->delete();
        }
    }

    /**
     * Stamp the printed lot number onto the batch's positions and mirror each
     * allocation into ingredients, split across the outputs by fill weight in
     * whole hundredths (the legacy column's precision).
     */
    public function mirrorConsumption(ProductionBatch $batch): void
    {
        $outputs = $batch->outputs->filter(fn (BatchOutput $output): bool => $output->legacy_bottle_position_id !== null)->values();

        BottlePosition::query()
            ->whereKey($outputs->pluck('legacy_bottle_position_id'))
            ->get()
            ->each(fn (BottlePosition $position) => $position->updateQuietly(['charge' => $batch->printed_lot_number]));

        if ($outputs->isEmpty()) {
            return;
        }

        $weights = $outputs->map(fn (BatchOutput $output): int => $output->quantity * Thousandths::parse($output->getRawOriginal('unit_fill_weight')))->all();

        foreach ($batch->allocations as $allocation) {
            /** @var BatchAllocation $allocation */
            $hundredths = intdiv(Thousandths::parse($allocation->getRawOriginal('actual_quantity')) + 5, 10);

            foreach ($this->apportion($hundredths, $weights) as $index => $share) {
                Ingredient::query()->createQuietly([
                    'bottle_position_id' => $outputs[$index]->legacy_bottle_position_id,
                    'herb_id' => $allocation->bag->herb_id,
                    'bag_id' => $allocation->bag_id,
                    'amount' => number_format($share / 100, 2, '.', ''),
                ]);
            }
        }
    }

    /**
     * Remove the mirrored ingredients of a reversed batch.
     */
    public function forgetConsumption(ProductionBatch $batch): void
    {
        Ingredient::query()
            ->whereIn('bottle_position_id', $batch->outputs()->whereNotNull('legacy_bottle_position_id')->pluck('legacy_bottle_position_id'))
            ->delete();
    }

    /**
     * Split a whole amount by weight with the largest-remainder method, so the
     * parts always add up exactly.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    private function apportion(int $amount, array $weights): array
    {
        $total = array_sum($weights);

        if ($total === 0) {
            $weights = array_fill(0, count($weights), 1);
            $total = count($weights);
        }

        $shares = [];
        $remainders = [];

        foreach ($weights as $index => $weight) {
            $shares[$index] = intdiv($amount * $weight, $total);
            $remainders[$index] = ($amount * $weight) % $total;
        }

        arsort($remainders);

        foreach (array_slice(array_keys($remainders), 0, $amount - array_sum($shares)) as $index) {
            $shares[$index]++;
        }

        return $shares;
    }
}

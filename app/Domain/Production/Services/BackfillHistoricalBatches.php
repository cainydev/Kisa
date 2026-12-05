<?php

namespace App\Domain\Production\Services;

use App\Domain\Catalog\Models\RecipeVersion;
use App\Domain\Production\DTOs\BatchBackfillReport;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Shared\Models\NumberSequence;
use App\Domain\Stock\Support\Thousandths;
use App\Models\BottlePosition;
use App\Models\Ingredient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Groups the legacy bottle positions into production batches. Positions of
 * one run, product, set of drawn containers and printed charge were mixed
 * together, so they become one batch with one output each. The printed lot
 * number is checked against the containers actually drawn: a single-lot
 * number must match its lot, and generated numbers must be unique. Anything
 * that does not hold up is kept as printed but flagged, never invented.
 *
 * Runs once; the stock ledger is not touched.
 */
class BackfillHistoricalBatches
{
    private const NOT_CALCULATABLE = 'CHARGE_NOT_CALCULATABLE';

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, true> */
    private array $seenGenerated = [];

    public function run(): BatchBackfillReport
    {
        if (DB::table('production_batches')->exists()) {
            return new BatchBackfillReport(alreadyBackfilled: true);
        }

        $this->counts = array_fill_keys([
            'batches', 'posted', 'draft', 'outputs', 'allocations', 'verified', 'unverified', 'generated', 'collisions',
        ], 0);
        $this->seenGenerated = [];

        return DB::transaction(function (): BatchBackfillReport {
            $recipes = RecipeVersion::query()->whereNull('superseded_at')->with('lines')->get()->keyBy('product_id');

            BottlePosition::query()
                ->with(['bottle', 'variant.product', 'ingredients.bag.lot'])
                ->orderBy('id')
                ->get()
                ->filter(fn (BottlePosition $position): bool => $position->variant !== null && $position->bottle !== null)
                ->groupBy(fn (BottlePosition $position): string => implode('|', [
                    $position->bottle_id,
                    $position->variant->product_id,
                    $position->ingredients->pluck('bag_id')->unique()->sort()->implode(','),
                    mb_strtolower(trim((string) $position->charge)),
                ]))
                ->each(fn (Collection $group) => $this->createBatch($group, $recipes->get($group->first()->variant->product_id)));

            $this->seedSequences();

            return new BatchBackfillReport(
                batchesCreated: $this->counts['batches'],
                postedBatches: $this->counts['posted'],
                draftBatches: $this->counts['draft'],
                outputsMigrated: $this->counts['outputs'],
                allocationsMigrated: $this->counts['allocations'],
                verifiedPassthroughs: $this->counts['verified'],
                unverifiedNumbers: $this->counts['unverified'],
                generatedNumbers: $this->counts['generated'],
                legacyCollisions: $this->counts['collisions'],
            );
        });
    }

    /**
     * @param  Collection<int, BottlePosition>  $positions
     */
    private function createBatch(Collection $positions, ?RecipeVersion $recipe): void
    {
        $first = $positions->first();
        $bottle = $first->bottle;
        $posted = $positions->contains(fn (BottlePosition $position): bool => $position->ingredients->isNotEmpty() || (bool) $position->uploaded);
        $draws = $this->draws($positions);

        $batch = ProductionBatch::create([
            'bottle_id' => $bottle->id,
            'product_id' => $first->variant->product_id,
            'recipe_version_id' => $recipe?->id,
            'status' => $posted ? BatchStatus::Posted : BatchStatus::Draft,
            'posted_at' => $posted ? $bottle->date : null,
            'posted_by' => $posted ? $bottle->user_id : null,
            ...($posted ? $this->lotNumber(trim((string) $first->charge), $recipe, $draws) : []),
        ]);

        foreach ($positions as $position) {
            BatchOutput::create([
                'production_batch_id' => $batch->id,
                'item_id' => $position->variant->item_id,
                'variant_id' => $position->variant_id,
                'legacy_bottle_position_id' => $position->id,
                'quantity' => $position->count,
                'unit_fill_weight' => Thousandths::format(Thousandths::parse((int) $position->variant->size)),
                'uploaded_to_external' => (bool) $position->uploaded,
            ]);
        }

        foreach ($draws as $draw) {
            BatchAllocation::create([
                'production_batch_id' => $batch->id,
                'allocation_key' => BatchAllocation::makeKey($batch->id, $draw['item_id'], $draw['lot_id'], $draw['bag_id']),
                'item_id' => $draw['item_id'],
                'lot_id' => $draw['lot_id'],
                'bag_id' => $draw['bag_id'],
                'planned_quantity' => Thousandths::format($draw['quantity']),
                'actual_quantity' => Thousandths::format($draw['quantity']),
            ]);
        }

        $this->counts['batches']++;
        $this->counts[$posted ? 'posted' : 'draft']++;
        $this->counts['outputs'] += $positions->count();
        $this->counts['allocations'] += $draws->count();
    }

    /**
     * The group's draws, one per container, with the summed quantity.
     *
     * @param  Collection<int, BottlePosition>  $positions
     * @return Collection<int, array{item_id: int, lot_id: int, bag_id: int, quantity: int}>
     */
    private function draws(Collection $positions): Collection
    {
        return $positions
            ->flatMap(fn (BottlePosition $position): Collection => $position->ingredients)
            ->filter(fn (Ingredient $ingredient): bool => $ingredient->bag?->lot !== null)
            ->groupBy('bag_id')
            ->map(fn (Collection $ingredients): array => [
                'item_id' => $ingredients->first()->bag->lot->item_id,
                'lot_id' => $ingredients->first()->bag->lot_id,
                'bag_id' => $ingredients->first()->bag_id,
                'quantity' => $ingredients->sum(fn (Ingredient $ingredient): int => Thousandths::parse($ingredient->getRawOriginal('amount') ?? 0)),
            ])
            ->values();
    }

    /**
     * Verify the legacy charge against what was drawn.
     *
     * @param  Collection<int, array{item_id: int, lot_id: int, bag_id: int, quantity: int}>  $draws
     * @return array<string, mixed>
     */
    private function lotNumber(string $charge, ?RecipeVersion $recipe, Collection $draws): array
    {
        if ($charge === '' || $charge === self::NOT_CALCULATABLE) {
            return $this->unverified(null, 'Legacy position had no calculable charge');
        }

        if ($draws->isEmpty()) {
            return $this->unverified($charge, 'No containers were recorded for this run');
        }

        $lotIds = $draws->pluck('lot_id')->unique();

        if (($recipe?->lines->count() ?? 0) <= 1 && $lotIds->count() === 1) {
            $lot = DB::table('lots')->where('id', $lotIds->first())->first(['id', 'supplier_lot_number']);

            if (mb_strtolower($charge) === mb_strtolower($lot->supplier_lot_number)) {
                $this->counts['verified']++;

                return [
                    'printed_lot_number' => $lot->supplier_lot_number,
                    'is_generated_lot_number' => false,
                    'provenance_lot_id' => $lot->id,
                ];
            }

            return $this->unverified($charge, "Printed '{$charge}' does not match drawn lot '{$lot->supplier_lot_number}' (lot #{$lot->id})");
        }

        if (isset($this->seenGenerated[$charge])) {
            $this->counts['collisions']++;

            return [
                ...$this->unverified($charge, "Generated number '{$charge}' was already printed on another historical batch"),
                'is_generated_lot_number' => true,
            ];
        }

        $this->seenGenerated[$charge] = true;
        $this->counts['generated']++;

        return [
            'printed_lot_number' => $charge,
            'is_generated_lot_number' => true,
            'generated_lot_number' => $charge,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unverified(?string $printed, string $discrepancy): array
    {
        $this->counts['unverified']++;

        return [
            'printed_lot_number' => $printed,
            'is_generated_lot_number' => false,
            'printed_number_unverified' => true,
            'printed_number_discrepancy' => $discrepancy,
        ];
    }

    /**
     * Advance each day's batch sequence past the generated numbers already
     * printed, so a new batch on that day can never repeat one.
     */
    private function seedSequences(): void
    {
        $highest = [];

        foreach (array_keys($this->seenGenerated) as $number) {
            if (preg_match('/^(\d{6})(\d+)$/', (string) $number, $parts) === 1) {
                $key = "batch_charge:{$parts[1]}";
                $highest[$key] = max($highest[$key] ?? 0, (int) $parts[2]);
            }
        }

        foreach ($highest as $key => $value) {
            $sequence = NumberSequence::query()->firstOrNew(['key' => $key], ['last_value' => 0]);
            $sequence->last_value = max((int) $sequence->last_value, $value);
            $sequence->save();
        }
    }
}

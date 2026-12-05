<?php

use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Stock\Support\Thousandths;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Groups the historical bottle positions into production batches. Positions
 * of one run, product, set of drawn containers and printed charge were mixed
 * together, so they become one batch with one output each. The printed lot
 * number is checked against the containers actually drawn: a single-lot
 * number must match its lot, and generated numbers must be unique. Anything
 * that does not hold up is kept as printed but flagged, never invented.
 *
 * Reads the legacy rows through the query builder (they are retired later),
 * writes through the query builder too, and runs once; the stock ledger is
 * not touched.
 */
return new class extends Migration
{
    private const NOT_CALCULATABLE = 'CHARGE_NOT_CALCULATABLE';

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, true> */
    private array $seenGenerated = [];

    public function up(): void
    {
        if (DB::table('production_batches')->exists()) {
            return;
        }

        $this->counts = array_fill_keys([
            'batches', 'posted', 'draft', 'outputs', 'allocations', 'verified', 'unverified', 'generated', 'collisions',
        ], 0);
        $this->seenGenerated = [];

        DB::transaction(function (): void {
            $recipes = $this->activeRecipes();
            $draws = $this->drawsPerPosition();

            DB::table('bottle_positions')
                ->join('bottles', 'bottles.id', '=', 'bottle_positions.bottle_id')
                ->join('variants', 'variants.id', '=', 'bottle_positions.variant_id')
                ->select([
                    'bottle_positions.id', 'bottle_positions.bottle_id', 'bottle_positions.variant_id', 'bottle_positions.count',
                    'bottle_positions.charge', 'bottle_positions.uploaded',
                    'bottles.date', 'bottles.user_id',
                    'variants.product_id', 'variants.item_id as variant_item_id', 'variants.size',
                ])
                ->orderBy('bottle_positions.id')
                ->get()
                ->groupBy(fn (object $position): string => implode('|', [
                    $position->bottle_id,
                    $position->product_id,
                    $draws->get($position->id, collect())->pluck('container_id')->unique()->sort()->implode(','),
                    mb_strtolower(trim((string) $position->charge)),
                ]))
                ->each(fn (Collection $group) => $this->createBatch($group, $draws, $recipes->get($group->first()->product_id)));

            $this->seedSequences();
        });

        Log::info('Historical production batch backfill finished.', $this->counts);
    }

    /**
     * Remove the batches through the query builder (the models refuse to
     * delete posted batches). Legacy bottle positions are left as they are.
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            DB::table('batch_allocations')->delete();
            DB::table('batch_outputs')->delete();
            DB::table('production_batches')->delete();

            DB::table('number_sequences')->where('key', 'like', 'batch_charge:%')->delete();
        });
    }

    /**
     * The recipe in force per product: its version id and how many lines it has.
     *
     * @return Collection<int, object>
     */
    private function activeRecipes(): Collection
    {
        return DB::table('recipe_versions')
            ->whereNull('superseded_at')
            ->leftJoin('recipe_lines', 'recipe_lines.recipe_version_id', '=', 'recipe_versions.id')
            ->groupBy('recipe_versions.id', 'recipe_versions.product_id')
            ->selectRaw('recipe_versions.id, recipe_versions.product_id, COUNT(recipe_lines.id) as line_count')
            ->get()
            ->keyBy('product_id');
    }

    /**
     * Every recorded draw per position, with its container's lot and item.
     *
     * @return Collection<int, Collection<int, object>>
     */
    private function drawsPerPosition(): Collection
    {
        return DB::table('ingredients')
            ->join('stock_containers', 'stock_containers.id', '=', 'ingredients.bag_id')
            ->select('ingredients.bottle_position_id', 'ingredients.bag_id as container_id', 'ingredients.amount', 'stock_containers.lot_id', 'stock_containers.item_id')
            ->orderBy('ingredients.id')
            ->get()
            ->groupBy('bottle_position_id');
    }

    /**
     * @param  Collection<int, object>  $positions
     * @param  Collection<int, Collection<int, object>>  $draws
     */
    private function createBatch(Collection $positions, Collection $draws, ?object $recipe): void
    {
        $first = $positions->first();
        $groupDraws = $positions->flatMap(fn (object $position): Collection => $draws->get($position->id, collect()));
        $posted = $groupDraws->isNotEmpty() || $positions->contains(fn (object $position): bool => (bool) $position->uploaded);
        $perContainer = $this->summedDraws($groupDraws);
        $now = now();

        $batchId = DB::table('production_batches')->insertGetId([
            'bottle_id' => $first->bottle_id,
            'product_id' => $first->product_id,
            'recipe_version_id' => $recipe?->id,
            'status' => $posted ? BatchStatus::Posted->value : BatchStatus::Draft->value,
            'posted_at' => $posted ? $first->date : null,
            'posted_by' => $posted ? $first->user_id : null,
            ...($posted ? $this->lotNumber(trim((string) $first->charge), $recipe, $perContainer) : []),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ($positions as $position) {
            DB::table('batch_outputs')->insert([
                'production_batch_id' => $batchId,
                'item_id' => $position->variant_item_id,
                'variant_id' => $position->variant_id,
                'legacy_bottle_position_id' => $position->id,
                'quantity' => $position->count,
                'unit_fill_weight' => Thousandths::format(Thousandths::parse((int) $position->size)),
                'uploaded_to_external' => (bool) $position->uploaded,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ($perContainer as $draw) {
            DB::table('batch_allocations')->insert([
                'production_batch_id' => $batchId,
                'allocation_key' => "{$batchId}:{$draw['item_id']}:{$draw['lot_id']}:{$draw['container_id']}",
                'item_id' => $draw['item_id'],
                'lot_id' => $draw['lot_id'],
                'container_id' => $draw['container_id'],
                'planned_quantity' => Thousandths::format($draw['quantity']),
                'actual_quantity' => Thousandths::format($draw['quantity']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->counts['batches']++;
        $this->counts[$posted ? 'posted' : 'draft']++;
        $this->counts['outputs'] += $positions->count();
        $this->counts['allocations'] += $perContainer->count();
    }

    /**
     * The group's draws, one per container, with the summed quantity.
     *
     * @param  Collection<int, object>  $draws
     * @return Collection<int, array{item_id: int, lot_id: int, container_id: int, quantity: int}>
     */
    private function summedDraws(Collection $draws): Collection
    {
        return $draws
            ->filter(fn (object $draw): bool => $draw->lot_id !== null)
            ->groupBy('container_id')
            ->map(fn (Collection $rows): array => [
                'item_id' => (int) $rows->first()->item_id,
                'lot_id' => (int) $rows->first()->lot_id,
                'container_id' => (int) $rows->first()->container_id,
                'quantity' => $rows->sum(fn (object $row): int => Thousandths::parse($row->amount ?? 0)),
            ])
            ->values();
    }

    /**
     * Verify the legacy charge against what was drawn.
     *
     * @param  Collection<int, array{item_id: int, lot_id: int, container_id: int, quantity: int}>  $draws
     * @return array<string, mixed>
     */
    private function lotNumber(string $charge, ?object $recipe, Collection $draws): array
    {
        if ($charge === '' || $charge === self::NOT_CALCULATABLE) {
            return $this->unverified(null, 'Legacy position had no calculable charge');
        }

        if ($draws->isEmpty()) {
            return $this->unverified($charge, 'No containers were recorded for this run');
        }

        $lotIds = $draws->pluck('lot_id')->unique();

        if ((int) ($recipe?->line_count ?? 0) <= 1 && $lotIds->count() === 1) {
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

        $now = now();

        foreach ($highest as $key => $value) {
            $current = (int) DB::table('number_sequences')->where('key', $key)->value('last_value');

            DB::table('number_sequences')->updateOrInsert(['key' => $key], [
                'last_value' => max($current, $value),
                'updated_at' => $now,
                'created_at' => $now,
            ]);
        }
    }
};

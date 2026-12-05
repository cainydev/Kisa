<?php

namespace App\Services\Production;

use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchOutput;
use App\Models\Bottle;
use App\Models\Order;
use App\Models\OrderPosition;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Collection;

/**
 * Works out which variants must be bottled to fulfil the open (paid, unshipped)
 * orders, and how many of each. Billbee has already decremented stock when an
 * order arrived, so a negative variant stock is exactly the open shortfall to
 * produce; for common sizes the shortfall is topped up with a sales-based
 * projection so a batch also covers near-term demand.
 */
class ProductionPlanner
{
    private const MIN_BATCH_SIZE = 1;

    /**
     * @return Collection<int, array{
     *     variant_id: int,
     *     variant_label: string,
     *     stock: int,
     *     in_flight: int,
     *     min_needed_quantity: int,
     *     order_references: list<mixed>,
     *     per_variant_materials: iterable,
     *     original_positions: list<int>
     * }>
     */
    public function plan(ProductionPlan $plan): Collection
    {
        $inFlight = $this->inFlightUnits();

        return $this->openOrderPositions($plan)
            ->groupBy(fn (OrderPosition $position) => $position->variant_id)
            ->mapWithKeys(fn (Collection $group) => $this->planForVariant($group, $plan, $inFlight))
            ->collect();
    }

    /**
     * Units per variant already on their way: batches not yet posted, and
     * posted batches whose units have not reached Billbee yet (so they are
     * still missing from the variant's stock there).
     *
     * @return Collection<int, int> variant id => units
     */
    private function inFlightUnits(): Collection
    {
        return BatchOutput::query()
            ->join('production_batches', 'production_batches.id', '=', 'batch_outputs.production_batch_id')
            ->whereNotNull('batch_outputs.variant_id')
            ->where(fn ($query) => $query
                ->whereIn('production_batches.status', [
                    BatchStatus::Draft->value,
                    BatchStatus::Confirmed->value,
                    BatchStatus::InProgress->value,
                ])
                ->orWhere(fn ($posted) => $posted
                    ->where('production_batches.status', BatchStatus::Posted->value)
                    ->where('batch_outputs.uploaded_to_external', false)))
            ->groupBy('batch_outputs.variant_id')
            ->selectRaw('batch_outputs.variant_id as variant_id, SUM(batch_outputs.quantity) as units')
            ->pluck('units', 'variant_id')
            ->map(fn ($units): int => (int) $units);
    }

    /**
     * Order positions for paid-but-unshipped orders created since the window start.
     *
     * @return Collection<int, OrderPosition>
     */
    private function openOrderPositions(ProductionPlan $plan): Collection
    {
        return Order::with(['positions.variant.forecast', 'positions.variant.product.activeRecipeVersion.lines', 'positions.order'])
            ->whereNotNull('paid_at')
            ->whereNull('shipped_at')
            ->where('created_at', '>=', $plan->since)
            ->whereHas('positions')
            ->get()
            ->flatMap(fn (Order $order) => $order->positions
                ->map(fn (OrderPosition $position) => $position->setRelation('order', $order)));
    }

    /**
     * @param  Collection<int, OrderPosition>  $group
     * @param  Collection<int, int>  $inFlight
     * @return array<int, array<string, mixed>>
     */
    private function planForVariant(Collection $group, ProductionPlan $plan, Collection $inFlight): array
    {
        $variant = $group->first()->variant ?? Variant::find($group->first()->variant_id);
        $stock = $variant?->stock ?? 0;

        // Only variants that are actually short (Billbee already decremented on
        // order) need production.
        if ($variant === null || $stock >= 0) {
            return [];
        }

        // Units already being made or waiting for upload cover part of the
        // shortfall; a variant they cover completely needs no new batch.
        $inFlightUnits = $inFlight->get($variant->id, 0);
        $shortfall = -$stock - $inFlightUnits;

        if ($shortfall <= 0) {
            return [];
        }

        $quantity = max(self::MIN_BATCH_SIZE, $shortfall);

        if ($variant->size <= $plan->extrapolateMaxSize) {
            // In-flight units count towards the near-term buffer too, so
            // planning again does not add another full projection on top.
            $projected = (int) ceil($plan->extrapolateMonths * ($variant->forecast?->forecastMonthlyUsage() ?? 0));
            $quantity = max($quantity, max(0, $projected - $inFlightUnits));
        }

        $quantity = $plan->round($quantity);

        return [
            $variant->id => [
                'variant_id' => $variant->id,
                'variant_label' => $variant->title ?? $variant->name ?? '#'.$variant->id,
                'stock' => $stock,
                'in_flight' => $inFlightUnits,
                'min_needed_quantity' => $quantity,
                'order_references' => $group
                    ->map(fn (OrderPosition $p) => $p->order?->order_number ?? $p->order?->reference ?? $p->order_id)
                    ->unique()->values()->all(),
                'per_variant_materials' => $variant->materialsNeededFor($quantity),
                'original_positions' => $group->pluck('id')->all(),
            ],
        ];
    }

    /**
     * Create a production run from planned rows: one draft batch per product,
     * with one output per row at its planned (already rounded) quantity.
     *
     * @param  Collection<int, array{variant_id: int, min_needed_quantity: int}>  $rows
     */
    public function createBottle(Collection $rows, User $user): Bottle
    {
        $bottle = Bottle::create([
            'date' => now(),
            'user_id' => $user->id,
            'note' => 'Auto bottle '.now()->format('Y-m-d H:i'),
        ]);

        $variants = Variant::query()->whereKey($rows->pluck('variant_id'))->get()->keyBy('id');

        $rows->groupBy(fn (array $row): int => $variants->get($row['variant_id'])->product_id)
            ->each(fn (Collection $productRows, int $productId) => app(CreateProductionBatch::class)->execute(
                $bottle,
                Product::findOrFail($productId),
                $productRows->map(fn (array $row): BatchOutputInput => new BatchOutputInput($row['variant_id'], $row['min_needed_quantity']))->values()->all(),
            ));

        return $bottle;
    }
}

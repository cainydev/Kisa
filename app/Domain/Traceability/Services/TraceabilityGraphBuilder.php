<?php

namespace App\Domain\Traceability\Services;

use App\Domain\Catalog\Models\Item;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Traceability\DTOs\TraceQuery;
use App\Domain\Traceability\Support\GraphAccumulator;
use App\Models\Bottle;
use App\Models\Delivery;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Builds the layered supply-chain graph of a trace:
 *
 *   Lieferant → Lieferung → (Rohstoff) → Gebinde → Ansatz → Produkt / Variante
 *
 * from deliveries, lots, containers, batch allocations and posted production
 * batches. Only posted batches count as consumption: drafts drew nothing and
 * reversed batches gave everything back. Each anchor shows the one direction
 * that answers its question, with material tiers where a flat fan-out would
 * explode:
 *
 *   charge    → containers and batches carrying the lot number, both directions
 *   container → its origin, then the batches it fed
 *   batch     → the containers it drew from (with origin), then its variants
 *   run       → every posted batch of the run, like batch
 *   delivery  → material tiers → the containers delivered
 *   supplier  → its deliveries → material tiers → containers
 *   item      → its containers (with origin) → the products it went into
 *   product   → material tiers ← the containers actually used ← origin
 *   variant   → like product, scoped to one size
 */
class TraceabilityGraphBuilder
{
    public function __construct(private ComplianceEvaluator $compliance) {}

    /**
     * @return array{nodes: list<array{data: array<string, mixed>}>, edges: list<array{data: array<string, mixed>}>, anchor: string|null}
     */
    public function build(TraceQuery $query): array
    {
        if (! $query->hasSubject()) {
            return (new GraphAccumulator)->result();
        }

        $graph = match ($query->type) {
            'charge' => $this->charge($query),
            'container' => $this->container($query),
            'batch' => $this->batch($query),
            'run' => $this->run($query),
            'delivery' => $this->delivery($query),
            'supplier' => $this->supplier($query),
            'item' => $this->item($query),
            'product' => $this->product($query),
            'variant' => $this->variant($query),
        };

        return $graph->result();
    }

    /**
     * Containers whose lot number matches, and posted batches printed with it.
     *
     * @return array{containers: Collection<int, StockContainer>, batches: Collection<int, ProductionBatch>}
     */
    public function chargeMatches(string $charge): array
    {
        $needle = mb_strtolower(trim($charge));

        return [
            'containers' => $this->containerQuery()
                ->where(fn (Builder $query) => $query
                    ->whereRaw('LOWER(stock_containers.charge) = ?', [$needle])
                    ->orWhereHas('lot', fn (Builder $lot) => $lot->whereRaw('LOWER(supplier_lot_number) = ?', [$needle])))
                ->orderBy('id')
                ->get(),
            'batches' => $this->batchQuery()
                ->whereRaw('LOWER(printed_lot_number) = ?', [$needle])
                ->orderBy('id')
                ->get(),
        ];
    }

    private function charge(TraceQuery $query): GraphAccumulator
    {
        ['containers' => $containers, 'batches' => $batches] = $this->chargeMatches((string) $query->charge);

        $g = new GraphAccumulator($containers->isNotEmpty()
            ? "container:{$containers->first()->id}"
            : ($batches->isNotEmpty() ? "batch:{$batches->first()->id}" : null));

        $fed = $this->batchesFedBy($containers->modelKeys());

        foreach ($containers as $container) {
            $this->emitContainerWithOrigin($g, $container);

            foreach ($fed->get($container->id, collect()) as $batch) {
                $this->emitBatch($g, $batch);
                $g->edge("container:{$container->id}", "batch:{$batch->id}", gap: $this->expiredIn($batch, $container->id));
            }
        }

        foreach ($batches as $batch) {
            $this->emitBatchWithInputs($g, $batch);
        }

        return $g;
    }

    private function container(TraceQuery $query): GraphAccumulator
    {
        $g = new GraphAccumulator("container:{$query->entityId}");
        $container = $this->containerQuery()->find($query->entityId);

        if ($container === null) {
            return $g;
        }

        $this->emitContainerWithOrigin($g, $container);

        foreach ($this->batchesFedBy([$container->id])->get($container->id, collect()) as $batch) {
            $this->emitBatch($g, $batch);
            $g->edge("container:{$container->id}", "batch:{$batch->id}", gap: $this->expiredIn($batch, $container->id));
        }

        return $g;
    }

    private function batch(TraceQuery $query): GraphAccumulator
    {
        $g = new GraphAccumulator("batch:{$query->entityId}");
        $batch = $this->batchQuery()->find($query->entityId);

        if ($batch !== null) {
            $this->emitBatchWithInputs($g, $batch, withOutputs: true);
        }

        return $g;
    }

    private function run(TraceQuery $query): GraphAccumulator
    {
        $g = new GraphAccumulator("run:{$query->entityId}");
        $run = Bottle::query()->find($query->entityId);

        if ($run === null) {
            return $g;
        }

        $g->node("run:{$run->id}", [
            'type' => 'run',
            'label' => 'Abfüllung',
            'sublabel' => $run->date?->format('d.m.Y'),
            'meta' => null,
            'gap' => false,
            'gapReasons' => [],
            'badge' => null,
        ]);

        foreach ($this->batchQuery()->where('bottle_id', $run->id)->get() as $batch) {
            $this->emitBatchWithInputs($g, $batch, withOutputs: true);
            $g->edge("run:{$run->id}", "batch:{$batch->id}");
        }

        return $g;
    }

    private function delivery(TraceQuery $query): GraphAccumulator
    {
        $g = new GraphAccumulator("delivery:{$query->entityId}");
        $delivery = Delivery::with('supplier', 'media')->find($query->entityId);

        if ($delivery === null) {
            return $g;
        }

        $this->emitSupplierDelivery($g, $delivery);
        $this->emitGroupedContainers($g, "delivery:{$delivery->id}", $this->containerQuery()->where('delivery_id', $delivery->id)->get());

        return $g;
    }

    private function supplier(TraceQuery $query): GraphAccumulator
    {
        $g = new GraphAccumulator("supplier:{$query->entityId}");
        $supplier = Supplier::query()->find($query->entityId);

        if ($supplier === null) {
            return $g;
        }

        $deliveries = Delivery::with('supplier', 'media')
            ->where('supplier_id', $supplier->id)
            ->when($query->from, fn ($q) => $q->whereDate('delivered_date', '>=', $query->from->toDateString()))
            ->when($query->to, fn ($q) => $q->whereDate('delivered_date', '<=', $query->to->toDateString()))
            ->get();

        $this->emitSupplier($g, $supplier, $deliveries->first());

        $containers = $this->containerQuery()->whereIn('delivery_id', $deliveries->modelKeys())->get()->groupBy('delivery_id');

        foreach ($deliveries as $delivery) {
            $this->emitSupplierDelivery($g, $delivery);
            $this->emitGroupedContainers($g, "delivery:{$delivery->id}", $containers->get($delivery->id, collect()));
        }

        return $g;
    }

    private function item(TraceQuery $query): GraphAccumulator
    {
        $g = new GraphAccumulator("item:{$query->entityId}");
        $item = Item::query()->find($query->entityId);

        if ($item === null) {
            return $g;
        }

        $itemNode = $this->emitItem($g, $item);

        $containers = $this->containerQuery()
            ->where('item_id', $item->id)
            ->when($query->hasWindow(), fn (Builder $q) => $q->whereHas('delivery', fn (Builder $d) => $d
                ->when($query->from, fn ($x) => $x->whereDate('delivered_date', '>=', $query->from->toDateString()))
                ->when($query->to, fn ($x) => $x->whereDate('delivered_date', '<=', $query->to->toDateString()))))
            ->get();

        foreach ($containers as $container) {
            $this->emitContainerWithOrigin($g, $container);
            $g->edge("container:{$container->id}", $itemNode);
        }

        $products = Product::with('type')
            ->whereIn('id', $this->postedBatches($query)
                ->whereHas('allocations', fn (Builder $a) => $a->whereIn('container_id', $containers->modelKeys()))
                ->select('product_id'))
            ->orderBy('name')
            ->get();

        foreach ($products as $product) {
            $this->emitProduct($g, $product);
            $g->edge($itemNode, "product:{$product->id}");
        }

        return $g;
    }

    private function product(TraceQuery $query): GraphAccumulator
    {
        $g = new GraphAccumulator("product:{$query->entityId}");
        $product = Product::with('type')->find($query->entityId);

        if ($product === null) {
            return $g;
        }

        $this->emitProduct($g, $product);
        $this->emitRecipeFanIn($g, "product:{$product->id}", $this->postedBatches($query)->where('product_id', $product->id));

        return $g;
    }

    private function variant(TraceQuery $query): GraphAccumulator
    {
        $g = new GraphAccumulator("variant:{$query->entityId}");
        $variant = Variant::with('product.type')->find($query->entityId);

        if ($variant === null) {
            return $g;
        }

        $this->emitVariant($g, $variant);
        $this->emitRecipeFanIn($g, "variant:{$variant->id}", $this->postedBatches($query)
            ->whereHas('outputs', fn (Builder $o) => $o->where('variant_id', $variant->id)));

        return $g;
    }

    /**
     * The containers the given batches drew from, grouped under material tiers.
     *
     * @param  Builder<ProductionBatch>  $batches
     */
    private function emitRecipeFanIn(GraphAccumulator $g, string $root, Builder $batches): void
    {
        $containers = $this->containerQuery()
            ->whereIn('id', BatchAllocation::query()->whereIn('production_batch_id', $batches->select('production_batches.id'))->select('container_id'))
            ->get();

        foreach ($containers->groupBy(fn (StockContainer $container): int => $container->item_id) as $group) {
            $itemNode = $this->emitItem($g, $group->first()->item, $group->count());
            $g->edge($itemNode, $root);

            foreach ($group as $container) {
                $this->emitContainerWithOrigin($g, $container);
                $g->edge("container:{$container->id}", $itemNode);
            }
        }
    }

    /**
     * @param  Collection<int, StockContainer>  $containers
     */
    private function emitGroupedContainers(GraphAccumulator $g, string $from, Collection $containers): void
    {
        foreach ($containers->groupBy(fn (StockContainer $container): int => $container->item_id) as $group) {
            $itemNode = $this->emitItem($g, $group->first()->item, $group->count());
            $g->edge($from, $itemNode);

            foreach ($group as $container) {
                $this->emitContainer($g, $container);
                $g->edge($itemNode, "container:{$container->id}");
            }
        }
    }

    private function emitBatchWithInputs(GraphAccumulator $g, ProductionBatch $batch, bool $withOutputs = false): void
    {
        $this->emitBatch($g, $batch);

        foreach ($batch->allocations->pluck('container')->filter()->unique('id') as $container) {
            $this->emitContainerWithOrigin($g, $container);
            $g->edge("container:{$container->id}", "batch:{$batch->id}", gap: $this->expiredIn($batch, $container->id));
        }

        if (! $withOutputs) {
            return;
        }

        foreach ($batch->outputs->pluck('variant')->filter()->unique('id') as $variant) {
            $this->emitVariant($g, $variant);
            $g->edge("batch:{$batch->id}", "variant:{$variant->id}");
        }
    }

    private function emitContainer(GraphAccumulator $g, StockContainer $container): void
    {
        $reasons = $this->compliance->container($container);

        $g->node("container:{$container->id}", [
            'type' => 'container',
            'label' => $container->item?->name ?? 'Gebinde',
            'sublabel' => "Charge {$container->charge}",
            'meta' => trim("{$container->specification} · ".number_format($container->initialGrams() / 1000, 1, ',', '.').' kg', ' ·'),
            'gap' => $reasons !== [],
            'gapReasons' => $reasons,
            'badge' => $container->bio ? null : 'konv.',
        ]);
    }

    private function emitContainerWithOrigin(GraphAccumulator $g, StockContainer $container): void
    {
        $this->emitContainer($g, $container);

        $delivery = $container->delivery;

        if ($delivery?->supplier === null) {
            return;
        }

        $this->emitSupplierDelivery($g, $delivery);
        $g->edge("delivery:{$delivery->id}", "container:{$container->id}", gap: ! $this->compliance->deliveryPasses($delivery));
    }

    private function emitSupplier(GraphAccumulator $g, Supplier $supplier, ?Delivery $delivery): void
    {
        $code = $delivery?->frozenOekoCode();

        $g->node("supplier:{$supplier->id}", [
            'type' => 'supplier',
            'label' => $supplier->shortname ?: $supplier->company,
            'sublabel' => $code,
            'meta' => $delivery?->frozenControlBody(),
            'gap' => $delivery !== null && $code === null,
            'gapReasons' => $delivery !== null && $code === null ? [ComplianceEvaluator::NO_SNAPSHOT] : [],
            'badge' => $code,
        ]);
    }

    private function emitSupplierDelivery(GraphAccumulator $g, Delivery $delivery): void
    {
        if ($delivery->supplier === null) {
            return;
        }

        $this->emitSupplier($g, $delivery->supplier, $delivery);

        $certificate = array_values(array_diff($this->compliance->certificate($delivery), [ComplianceEvaluator::NO_SNAPSHOT]));
        $reasons = [...$this->compliance->delivery($delivery), ...$certificate];

        $g->node("delivery:{$delivery->id}", [
            'type' => 'delivery',
            'label' => $delivery->delivered_date?->format('d.m.Y') ?? '—',
            'sublabel' => $delivery->bioInspection()->isApproved() ? 'freigegeben' : 'gesperrt',
            'meta' => null,
            'gap' => $reasons !== [],
            'gapReasons' => $reasons,
        ]);

        $g->edge("supplier:{$delivery->supplier->id}", "delivery:{$delivery->id}");
    }

    private function emitBatch(GraphAccumulator $g, ProductionBatch $batch): void
    {
        $reasons = $this->compliance->batch($batch);
        $sizes = $batch->outputs->map(fn (BatchOutput $output): ?int => $output->variant?->size)->filter()->unique()->sort()->values();
        $units = (int) $batch->outputs->sum('quantity');

        $g->node("batch:{$batch->id}", [
            'type' => 'batch',
            'label' => ($batch->product?->name ?? 'Ansatz').($sizes->isNotEmpty() ? ' ('.$sizes->implode('/').'g)' : ''),
            'sublabel' => 'Charge '.($batch->printed_lot_number ?? '—'),
            'meta' => trim(($batch->bottle?->date?->format('d.m.Y') ?? '')." · {$units} Stk", ' ·'),
            'count' => $units,
            'gap' => $reasons !== [],
            'gapReasons' => $reasons,
            'badge' => $batch->product?->type?->compound ? 'Mischung' : null,
        ]);
    }

    private function emitProduct(GraphAccumulator $g, Product $product): void
    {
        $g->node("product:{$product->id}", [
            'type' => 'product',
            'label' => $product->name,
            'sublabel' => 'Produkt',
            'meta' => null,
            'gap' => false,
            'gapReasons' => [],
            'badge' => $product->type?->compound ? 'Mischung' : null,
        ]);
    }

    private function emitVariant(GraphAccumulator $g, Variant $variant): void
    {
        $g->node("variant:{$variant->id}", [
            'type' => 'variant',
            'label' => $variant->product?->name ?? 'Variante',
            'sublabel' => "{$variant->size} g",
            'meta' => $variant->sku,
            'gap' => false,
            'gapReasons' => [],
            'badge' => null,
        ]);
    }

    private function emitItem(GraphAccumulator $g, Item $item, ?int $containerCount = null): string
    {
        $id = "item:{$item->id}";

        $g->node($id, [
            'type' => 'item',
            'label' => $item->displayName(),
            'sublabel' => $containerCount !== null ? "{$containerCount} Gebinde" : 'Rohstoff',
            'meta' => null,
            'gap' => false,
            'gapReasons' => [],
            'badge' => null,
        ]);

        return $id;
    }

    private function expiredIn(ProductionBatch $batch, int $containerId): bool
    {
        return collect($this->compliance->expiredAllocations($batch))->contains('container_id', $containerId);
    }

    /**
     * Posted batches per container among the given ones.
     *
     * @param  list<int>  $containerIds
     * @return Collection<int, Collection<int, ProductionBatch>>
     */
    private function batchesFedBy(array $containerIds): Collection
    {
        if ($containerIds === []) {
            return collect();
        }

        $batches = $this->batchQuery()
            ->whereHas('allocations', fn (Builder $a) => $a->whereIn('container_id', $containerIds))
            ->get();

        return collect($containerIds)->mapWithKeys(fn (int $id): array => [
            $id => $batches->filter(fn (ProductionBatch $batch): bool => $batch->allocations->contains('container_id', $id))->values(),
        ]);
    }

    /**
     * Posted batches in the query's window (by run date).
     *
     * @return Builder<ProductionBatch>
     */
    private function postedBatches(TraceQuery $query): Builder
    {
        return ProductionBatch::query()
            ->where('status', BatchStatus::Posted->value)
            ->when($query->hasWindow(), fn (Builder $q) => $q->whereHas('bottle', fn (Builder $b) => $b
                ->when($query->from, fn ($x) => $x->where('date', '>=', $query->from->toDateTimeString()))
                ->when($query->to, fn ($x) => $x->where('date', '<=', $query->to->toDateTimeString()))));
    }

    /**
     * @return Builder<StockContainer>
     */
    private function containerQuery(): Builder
    {
        return StockContainer::query()->with(['item', 'lot', 'delivery.supplier', 'delivery.media']);
    }

    /**
     * Posted batches with everything the nodes and checks need.
     *
     * @return Builder<ProductionBatch>
     */
    private function batchQuery(): Builder
    {
        return ProductionBatch::query()
            ->where('status', BatchStatus::Posted->value)
            ->with([
                'bottle',
                'product.type',
                'outputs.variant',
                'allocations.container' => fn ($q) => $q->with(['item', 'lot', 'delivery.supplier', 'delivery.media']),
            ]);
    }
}

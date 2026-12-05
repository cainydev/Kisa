<?php

namespace App\Domain\Traceability\Services;

use App\Domain\Catalog\Models\Item;
use App\Domain\Catalog\Models\RecipeLine;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\BatchAllocation;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;
use App\Domain\Traceability\DTOs\TraceQuery;
use App\Models\Bottle;
use App\Models\Delivery;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Variant;
use App\Support\Weight;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Turns traced entities into what people read: the detail of one clicked
 * node, the summary of a whole graph, the printable audit document, and the
 * labels and search options of the anchor picker.
 */
class AuditDocumentPresenter
{
    public function __construct(
        private ComplianceEvaluator $compliance,
        private StockQuery $stock,
        private TraceabilityGraphBuilder $graphs,
    ) {}

    /**
     * @return array<string, string>
     */
    public static function typeLabels(): array
    {
        return [
            'charge' => 'Charge',
            'item' => 'Rohstoff',
            'product' => 'Produkt',
            'variant' => 'Variante',
            'delivery' => 'Lieferung',
            'supplier' => 'Lieferant',
            'container' => 'Gebinde',
            'batch' => 'Ansatz',
            'run' => 'Abfüllung',
        ];
    }

    // --- node detail ----------------------------------------------------------

    /**
     * The detail payload of one graph node, or null for unknown nodes.
     *
     * @return array<string, mixed>|null
     */
    public function nodeDetail(string $nodeId): ?array
    {
        [$type, $id] = array_pad(explode(':', $nodeId, 2), 2, null);

        if (! is_numeric($id)) {
            return null;
        }

        $id = (int) $id;

        return match ($type) {
            'supplier' => ($s = Supplier::with('certificates.bioInspector')->find($id)) ? $this->supplierDetail($s) : null,
            'delivery' => ($d = Delivery::with('supplier', 'media')->find($id)) ? $this->deliveryDetail($d) : null,
            'container' => ($b = StockContainer::query()->with('item', 'lot')->find($id)) ? $this->containerDetail($b) : null,
            'batch' => ($p = ProductionBatch::with('product.type', 'bottle', 'outputs.variant', 'allocations.container')->find($id)) ? $this->batchDetail($p) : null,
            'item' => ($i = Item::query()->find($id)) ? $this->itemDetail($i) : null,
            'product' => ($pr = Product::with('type', 'activeRecipeVersion.lines.item')->find($id)) ? $this->productDetail($pr) : null,
            'variant' => ($v = Variant::with('product.type', 'product.activeRecipeVersion.lines.item')->find($id)) ? $this->variantDetail($v) : null,
            'run' => ($r = Bottle::with('batches')->find($id)) ? $this->runDetail($r) : null,
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function supplierDetail(Supplier $supplier): array
    {
        $inspector = $supplier->currentBioInspector();

        return [
            'title' => $supplier->company,
            'rows' => array_values(array_filter([
                ['label' => 'Kurzname', 'value' => $supplier->shortname],
                ['label' => 'Kontrollstelle (aktuell)', 'value' => $inspector?->company],
                ['label' => 'Kontrollstellen-Nr. (aktuell)', 'value' => $inspector?->label, 'highlight' => true],
                $supplier->contact ? ['label' => 'Kontakt', 'value' => $supplier->contact] : null,
                $supplier->email ? ['label' => 'E-Mail', 'value' => $supplier->email] : null,
                $supplier->phone ? ['label' => 'Telefon', 'value' => $supplier->phone] : null,
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deliveryDetail(Delivery $delivery): array
    {
        $inspection = $delivery->bioInspection();
        $certificate = $delivery->certificateSummary();

        return [
            'title' => 'Lieferung vom '.($delivery->delivered_date?->format('d.m.Y') ?? '—'),
            'released' => $inspection->isApproved(),
            'checks' => $inspection->checks(),
            'rows' => array_values(array_filter([
                $certificate !== null ? ['label' => 'Zertifikat', 'value' => $certificate['certificate_number'] ?? '—', 'highlight' => true] : null,
                $certificate !== null ? ['label' => 'Gültig', 'value' => ($certificate['valid_from'] ?? '…').' – '.($certificate['valid_until'] ?? '…')] : null,
            ])),
            'findings' => [...$this->compliance->delivery($delivery), ...array_diff($this->compliance->certificate($delivery), [ComplianceEvaluator::NO_SNAPSHOT])],
            'documents' => array_values(array_filter([
                $this->documentRow($delivery, 'certificate', 'Zertifikat'),
                $this->documentRow($delivery, 'invoice', 'Rechnung'),
                $this->documentRow($delivery, 'deliveryNote', 'Lieferschein'),
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function containerDetail(StockContainer $container): array
    {
        $breakdown = $this->stock->containerBreakdown([$container->id])->first();

        return [
            'title' => $this->materialName($container),
            // Consumption bar (verworfen / verbraucht / übrig) in grams.
            'amount' => [
                'total' => round($breakdown->initial),
                'trashed' => round($breakdown->trashed),
                'used' => round($breakdown->used),
                'free' => round($breakdown->free),
            ],
            'findings' => $this->compliance->container($container),
            'rows' => array_values(array_filter([
                ['label' => 'Charge', 'value' => $container->charge, 'highlight' => true],
                ['label' => 'Spezifikation', 'value' => $container->specification],
                ['label' => 'Menge', 'value' => Weight::kilos($container->initialGrams(), 1)],
                ['label' => 'Bio', 'value' => $container->bio ? 'Ja' : 'Nein (konventionell)'],
                ['label' => 'MHD', 'value' => $container->bestbefore?->format('d.m.Y')],
                $container->steamed ? ['label' => 'Gedämpft', 'value' => $container->steamed->format('d.m.Y')] : null,
                ['label' => 'Status', 'value' => $container->status->label()],
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function batchDetail(ProductionBatch $batch): array
    {
        $units = (int) $batch->outputs->sum('quantity');

        return [
            'title' => $batch->product?->name ?? 'Ansatz',
            'count' => $units,
            'findings' => $this->compliance->batch($batch),
            'rows' => array_values(array_filter([
                ['label' => 'Charge', 'value' => $batch->printed_lot_number ?? '—', 'highlight' => true],
                ['label' => 'Abgefüllt am', 'value' => $batch->bottle?->date?->format('d.m.Y')],
                ['label' => 'Menge', 'value' => $units.' Stück'],
                ['label' => 'Varianten', 'value' => $batch->outputs->map(fn (BatchOutput $o): string => "{$o->quantity} × {$o->variant?->size} g")->implode(', ')],
                ['label' => 'Status', 'value' => $batch->status->getLabel()],
                ['label' => 'Typ', 'value' => $batch->product?->type?->compound ? 'Mischung' : 'Einzelrohstoff'],
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runDetail(Bottle $run): array
    {
        return [
            'title' => 'Abfüllung vom '.($run->date?->format('d.m.Y') ?? '—'),
            'rows' => [
                ['label' => 'Ansätze', 'value' => (string) $run->batches->count()],
                ['label' => 'Gebucht', 'value' => (string) $run->batches->where('status', BatchStatus::Posted)->count()],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function itemDetail(Item $item): array
    {
        $stock = $this->stock->onHandByItem([$item->id])->first();
        $fullName = $item->full_name;

        return [
            'title' => $item->displayName(),
            'rows' => array_values(array_filter([
                $fullName && $fullName !== $item->displayName() ? ['label' => 'Bezeichnung', 'value' => $fullName] : null,
                ['label' => 'Gebinde gesamt', 'value' => (string) StockContainer::query()->where('item_id', $item->id)->count()],
                ['label' => 'In Rezepten', 'value' => (string) RecipeLine::query()->where('item_id', $item->id)
                    ->whereHas('recipeVersion', fn (Builder $v) => $v->whereNull('superseded_at'))->count()],
                ['label' => 'Aktueller Bestand', 'value' => $this->grams($stock->total())],
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productDetail(Product $product): array
    {
        $recipe = $this->recipe($product);

        return [
            'title' => $product->name,
            'rows' => [
                ['label' => 'Typ', 'value' => $product->type?->compound ? 'Mischung' : 'Einzelrohstoff'],
                ['label' => 'Rohstoffe', 'value' => (string) count($recipe)],
                ['label' => 'Varianten', 'value' => (string) $product->variants()->count()],
            ],
            'recipe' => $recipe,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function variantDetail(Variant $variant): array
    {
        return [
            'title' => $variant->product?->name ?? 'Variante',
            'rows' => array_values(array_filter([
                ['label' => 'Größe', 'value' => $variant->size.' g', 'highlight' => true],
                $variant->sku ? ['label' => 'SKU', 'value' => $variant->sku] : null,
                ['label' => 'Typ', 'value' => $variant->product?->type?->compound ? 'Mischung' : 'Einzelrohstoff'],
            ])),
            'recipe' => $variant->product !== null ? $this->recipe($variant->product) : [],
        ];
    }

    /**
     * The product's recipe in force: material and share, largest first.
     *
     * @return list<array{material: string, percentage: float}>
     */
    public function recipe(Product $product): array
    {
        return ($product->activeRecipeVersion?->lines ?? collect())
            ->map(fn (RecipeLine $line): array => [
                'material' => $line->item?->displayName() ?? "#{$line->item_id}",
                'percentage' => (float) $line->percentage,
            ])
            ->sortBy([['percentage', 'desc'], ['material', 'asc']])
            ->values()
            ->all();
    }

    // --- graph summary --------------------------------------------------------

    /**
     * Aggregations describing the data shown in a graph.
     *
     * @param  array{nodes: list<array{data: array<string, mixed>}>}  $graph
     * @return array<string, mixed>
     */
    public function aggregates(array $graph): array
    {
        $nodes = collect($graph['nodes'])->map(fn (array $node): array => $node['data']);
        $batches = $nodes->where('type', 'batch');
        $flagged = $nodes->filter(fn (array $node): bool => (bool) ($node['gap'] ?? false));

        return [
            'suppliers' => $nodes->where('type', 'supplier')->count(),
            'deliveries' => $nodes->where('type', 'delivery')->count(),
            'containers' => $nodes->where('type', 'container')->count(),
            'batches' => $batches->count(),
            'unitsOut' => (int) $batches->sum(fn (array $batch): int => (int) ($batch['count'] ?? 0)),
            'flaggedNodes' => $flagged->count(),
            'gapGroups' => $flagged
                ->flatMap(fn (array $node): array => $node['gapReasons'] ?? [])
                ->countBy()
                ->sortDesc()
                ->map(fn (int $count, string $reason): array => ['reason' => $reason, 'count' => $count])
                ->values()
                ->all(),
            'materials' => $nodes->where('type', 'container')->pluck('label')->unique()->sort()->values()->all(),
        ];
    }

    // --- print document -------------------------------------------------------

    /**
     * The audit document for a trace: one of six shapes (`mode`), each kept to
     * what is related to the subject, plus every compliance finding as a flag.
     *
     * @return array<string, mixed>
     */
    public function printData(TraceQuery $query): array
    {
        return [
            'subjectType' => self::typeLabels()[$query->type] ?? 'Auswahl',
            ...match ($query->type) {
                'delivery' => $this->printDelivery($query),
                'supplier' => $this->printSupplier($query),
                'item' => $this->printItem($query),
                'product', 'variant' => $this->printProduct($query),
                'batch', 'run' => $this->printBatches($query),
                default => $this->printContainers($query),
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function printContainers(TraceQuery $query): array
    {
        $containers = $query->type === 'charge'
            ? $this->graphs->chargeMatches((string) $query->charge)['containers']
            : StockContainer::query()->with(['item', 'lot', 'delivery.supplier', 'delivery.media'])->whereKey($query->entityId)->get();

        $breakdowns = $this->stock->containerBreakdown($containers->modelKeys());
        $usage = $this->usageByContainer($containers->modelKeys());

        $rows = $containers->map(fn (StockContainer $container): array => [
            ...$this->containerRow($container),
            'emptied' => ! $container->isOpen(),
            'balance' => $breakdowns->get($container->id)?->toArray() ?? ['total' => 0, 'trashed' => 0, 'used' => 0, 'free' => 0],
            'usage' => $usage->get($container->id, collect()),
        ]);

        return [
            'mode' => 'container',
            'subjectLabel' => $this->label($query),
            'rows' => $rows,
            'flags' => $this->flags($rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function printDelivery(TraceQuery $query): array
    {
        $delivery = Delivery::with('supplier', 'media')->find($query->entityId);

        if ($delivery === null) {
            return ['mode' => 'delivery', 'subjectLabel' => "#{$query->entityId}", 'flags' => [], 'header' => null, 'checks' => [], 'containers' => collect()];
        }

        $containers = StockContainer::query()->with(['item', 'lot', 'delivery.supplier', 'delivery.media'])
            ->where('delivery_id', $delivery->id)->get()
            ->map(fn (StockContainer $container): array => $this->containerRow($container))
            ->sortBy('material')->values();

        return [
            'mode' => 'delivery',
            'subjectLabel' => $this->label($query),
            'header' => $this->originHeader($delivery),
            'checks' => $delivery->bioInspection()->checks(),
            'containers' => $containers,
            'flags' => $this->flags($containers),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function printSupplier(TraceQuery $query): array
    {
        $supplier = Supplier::query()->find($query->entityId);

        $deliveries = Delivery::with('supplier', 'media')
            ->withCount('containers')
            ->where('supplier_id', $query->entityId)
            ->when($query->from, fn ($q) => $q->whereDate('delivered_date', '>=', $query->from->toDateString()))
            ->when($query->to, fn ($q) => $q->whereDate('delivered_date', '<=', $query->to->toDateString()))
            ->orderByDesc('delivered_date')
            ->get();

        $rows = $deliveries->map(fn (Delivery $delivery): array => [
            ...$this->originHeader($delivery),
            'containers' => $delivery->containers_count,
            'findings' => [...$this->compliance->delivery($delivery), ...$this->compliance->certificate($delivery)],
            'label' => 'Lieferung '.($delivery->delivered_date?->format('d.m.Y') ?? "#{$delivery->id}"),
        ]);

        return [
            'mode' => 'supplier',
            'subjectLabel' => $supplier?->company ?? "#{$query->entityId}",
            'deliveries' => $rows,
            'flags' => $rows->flatMap(fn (array $row): array => array_map(fn (string $f): string => "{$row['label']}: {$f}", $row['findings']))->unique()->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function printItem(TraceQuery $query): array
    {
        $item = Item::query()->find($query->entityId);

        if ($item === null) {
            return ['mode' => 'item', 'subjectLabel' => "#{$query->entityId}", 'flags' => [], 'stock' => '—', 'containers' => collect(), 'products' => collect()];
        }

        $containers = StockContainer::query()->with(['item', 'lot', 'delivery.supplier', 'delivery.media'])
            ->where('item_id', $item->id)
            ->when($query->hasWindow(), fn (Builder $q) => $q->whereHas('delivery', fn (Builder $d) => $d
                ->when($query->from, fn ($x) => $x->whereDate('delivered_date', '>=', $query->from->toDateString()))
                ->when($query->to, fn ($x) => $x->whereDate('delivered_date', '<=', $query->to->toDateString()))))
            ->get();

        $rows = $containers->map(fn (StockContainer $container): array => $this->containerRow($container))
            ->sortByDesc('delivery_date')->values();

        $products = Product::query()
            ->whereIn('id', ProductionBatch::query()
                ->where('status', BatchStatus::Posted->value)
                ->whereHas('allocations', fn (Builder $a) => $a->whereIn('container_id', $containers->modelKeys()))
                ->select('product_id'))
            ->orderBy('name')
            ->pluck('name')
            ->map(fn (string $name): array => ['product' => $name]);

        return [
            'mode' => 'item',
            'subjectLabel' => $item->displayName(),
            'stock' => $this->grams($this->stock->onHandByItem([$item->id])->first()->total()),
            'containers' => $rows,
            'products' => $products,
            'flags' => $this->flags($rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function printProduct(TraceQuery $query): array
    {
        $variant = $query->type === 'variant' ? Variant::with('product')->find($query->entityId) : null;
        $product = $query->type === 'variant'
            ? $variant?->product?->load('type', 'activeRecipeVersion.lines.item')
            : Product::with('type', 'activeRecipeVersion.lines.item')->find($query->entityId);

        $variantIds = $query->type === 'variant'
            ? [(int) $query->entityId]
            : Variant::query()->where('product_id', $query->entityId)->pluck('id')->all();

        $batches = $this->postedBatchesFor($query)
            ->whereHas('outputs', fn (Builder $o) => $o->whereIn('variant_id', $variantIds))
            ->get()
            ->sortByDesc(fn (ProductionBatch $batch) => $batch->bottle?->date)
            ->values();

        $rows = $batches->map(fn (ProductionBatch $batch): array => $this->batchRow($batch));

        $variants = Variant::query()->whereKey($variantIds)->orderBy('size')->get()
            ->map(fn (Variant $v): array => [
                'size' => $v->size,
                'sku' => $v->sku,
                'batches' => $batches->filter(fn (ProductionBatch $b): bool => $b->outputs->contains('variant_id', $v->id))->count(),
            ]);

        return [
            'mode' => 'product',
            'subjectLabel' => $this->label($query),
            'compound' => (bool) $product?->type?->compound,
            'recipe' => collect($product !== null ? $this->recipe($product) : []),
            'variants' => $variants,
            'batches' => $rows,
            'flags' => $this->batchFlags($rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function printBatches(TraceQuery $query): array
    {
        $batches = $this->postedBatchesFor(null)
            ->when($query->type === 'run', fn (Builder $q) => $q->where('bottle_id', $query->entityId), fn (Builder $q) => $q->whereKey($query->entityId))
            ->get();

        $rows = $batches->map(fn (ProductionBatch $batch): array => $this->batchRow($batch));

        return [
            'mode' => 'batch',
            'subjectLabel' => $this->label($query),
            'batches' => $rows,
            'flags' => $this->batchFlags($rows),
        ];
    }

    /**
     * @return Builder<ProductionBatch>
     */
    private function postedBatchesFor(?TraceQuery $query): Builder
    {
        return ProductionBatch::query()
            ->where('status', BatchStatus::Posted->value)
            ->with(['bottle', 'product.type', 'outputs.variant', 'allocations.container' => fn ($q) => $q->with(['item', 'lot', 'delivery.supplier', 'delivery.media'])])
            ->when($query?->hasWindow(), fn (Builder $q) => $q->whereHas('bottle', fn (Builder $b) => $b
                ->when($query->from, fn ($x) => $x->where('date', '>=', $query->from->toDateTimeString()))
                ->when($query->to, fn ($x) => $x->where('date', '<=', $query->to->toDateTimeString()))));
    }

    /**
     * @return array<string, mixed>
     */
    private function batchRow(ProductionBatch $batch): array
    {
        $expired = collect($this->compliance->expiredAllocations($batch))->pluck('container_id');

        return [
            'batch_id' => $batch->id,
            'product' => $batch->product?->name,
            'charge' => $batch->printed_lot_number,
            'date' => $batch->bottle?->date,
            'outputs' => $batch->outputs->map(fn (BatchOutput $o): array => ['size' => $o->variant?->size, 'count' => $o->quantity])->all(),
            'count' => (int) $batch->outputs->sum('quantity'),
            'findings' => $this->compliance->batch($batch),
            'containers' => $batch->allocations
                ->filter(fn (BatchAllocation $a): bool => $a->container !== null)
                ->map(fn (BatchAllocation $a): array => [
                    ...$this->containerRow($a->container),
                    'grams' => (float) $a->actual_quantity,
                    'expired' => $expired->contains($a->container_id),
                ])
                ->sortBy('material')
                ->values()
                ->all(),
        ];
    }

    /**
     * Where each container went: the posted batches that drew from it.
     *
     * @param  list<int>  $containerIds
     * @return Collection<int, Collection<int, array<string, mixed>>>
     */
    private function usageByContainer(array $containerIds): Collection
    {
        if ($containerIds === []) {
            return collect();
        }

        return BatchAllocation::query()
            ->whereIn('container_id', $containerIds)
            ->whereHas('batch', fn (Builder $b) => $b->where('status', BatchStatus::Posted->value))
            ->with(['batch.bottle', 'batch.product', 'batch.outputs.variant', 'batch.recipeVersion.lines'])
            ->get()
            ->groupBy('container_id')
            ->map(fn (Collection $allocations): Collection => $allocations->map(fn (BatchAllocation $a): array => [
                'product' => $a->batch->product?->name ?? 'Unbekannt',
                'sizes' => $a->batch->outputs->map(fn (BatchOutput $o): ?int => $o->variant?->size)->filter()->unique()->sort()->implode('/'),
                'charge' => $a->batch->printed_lot_number,
                'date' => $a->batch->bottle?->date,
                'count' => (int) $a->batch->outputs->sum('quantity'),
                'percentage' => (float) ($a->batch->recipeVersion?->lines->firstWhere('item_id', $a->item_id)?->percentage ?? 0),
                'grams' => (float) $a->actual_quantity,
            ])->sortByDesc('date')->values());
    }

    /**
     * Origin, compliance and identity of one container, for tables.
     *
     * @return array<string, mixed>
     */
    private function containerRow(StockContainer $container): array
    {
        return [
            ...$this->originHeader($container->delivery),
            'container_id' => $container->id,
            'material' => $this->materialName($container),
            'charge' => $container->charge,
            'specification' => $container->specification,
            'size' => Weight::kilos($container->initialGrams(), 1),
            'bestbefore' => $container->bestbefore,
            'bio' => (bool) $container->bio,
            'checks' => $container->delivery?->bioInspection()->checks() ?? [],
            'findings' => [
                ...$this->compliance->container($container),
                ...($container->delivery !== null ? [...$this->compliance->delivery($container->delivery), ...$this->compliance->certificate($container->delivery)] : []),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function originHeader(?Delivery $delivery): array
    {
        return [
            'supplier' => $delivery?->supplier?->company,
            'inspector' => $delivery?->frozenControlBody(),
            'oeko_code' => $delivery?->frozenOekoCode(),
            'delivery_date' => $delivery?->delivered_date,
            'released' => (bool) $delivery?->bioInspection()->isApproved(),
            'certificate' => (bool) $delivery?->getFirstMedia('certificate'),
            'documents' => [
                'Zertifikat' => (bool) $delivery?->getFirstMedia('certificate'),
                'Rechnung' => (bool) $delivery?->getFirstMedia('invoice'),
                'Lieferschein' => (bool) $delivery?->getFirstMedia('deliveryNote'),
            ],
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows  container rows
     * @return list<string>
     */
    private function flags(Collection $rows): array
    {
        return $rows
            ->flatMap(fn (array $row): array => array_map(fn (string $finding): string => "{$row['material']} (Charge {$row['charge']}): {$finding}", $row['findings']))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows  batch rows
     * @return list<string>
     */
    private function batchFlags(Collection $rows): array
    {
        return $rows
            ->flatMap(fn (array $row): array => [
                ...array_map(fn (string $finding): string => "Ansatz {$row['charge']}: {$finding}", $row['findings']),
                ...$this->flags(collect($row['containers'])),
            ])
            ->unique()
            ->values()
            ->all();
    }

    // --- anchor picker --------------------------------------------------------

    /**
     * Options for the anchor picker, narrowed by a search string.
     *
     * @return array<int, string>
     */
    public function searchEntities(string $type, string $search): array
    {
        $search = trim($search);
        $type = TraceQuery::normalizeType($type);

        return match ($type) {
            'item' => Item::query()->rawMaterials()->where('name', 'like', "%{$search}%")->orderBy('name')->limit(50)->pluck('name', 'id')->all(),
            'product' => Product::query()->where('name', 'like', "%{$search}%")->orderBy('name')->limit(50)->pluck('name', 'id')->all(),
            'supplier' => Supplier::query()
                ->where(fn ($q) => $q->where('shortname', 'like', "%{$search}%")->orWhere('company', 'like', "%{$search}%"))
                ->orderBy('shortname')->limit(50)->get()
                ->mapWithKeys(fn (Supplier $s): array => [$s->id => $s->shortname ?: $s->company])->all(),
            'variant' => Variant::query()->with('product')
                ->where(fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%"))->orWhere('sku', 'like', "%{$search}%"))
                ->limit(50)->get()
                ->mapWithKeys(fn (Variant $v): array => [$v->id => $this->variantLabel($v)])->all(),
            'container' => StockContainer::query()->with('item', 'lot')
                ->where(fn ($q) => $q->where('charge', 'like', "%{$search}%")->orWhereHas('item', fn ($h) => $h->where('name', 'like', "%{$search}%")))
                ->latest()->limit(50)->get()
                ->mapWithKeys(fn (StockContainer $b): array => [$b->id => $this->containerLabel($b)])->all(),
            'batch' => ProductionBatch::query()->with('product')
                ->where('status', BatchStatus::Posted->value)
                ->where(fn ($q) => $q->where('printed_lot_number', 'like', "%{$search}%")->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%")))
                ->latest('id')->limit(50)->get()
                ->mapWithKeys(fn (ProductionBatch $b): array => [$b->id => $this->batchLabel($b)])->all(),
            'run' => Bottle::query()->latest('date')->limit(50)->get()
                ->mapWithKeys(fn (Bottle $r): array => [$r->id => $this->runLabel($r)])->all(),
            'delivery' => Delivery::query()->with('supplier')
                ->where(fn ($q) => $q->whereHas('supplier', fn ($s) => $s->where('shortname', 'like', "%{$search}%")->orWhere('company', 'like', "%{$search}%"))
                    ->orWhere('delivered_date', 'like', "%{$search}%"))
                ->latest('delivered_date')->limit(50)->get()
                ->mapWithKeys(fn (Delivery $d): array => [$d->id => $this->deliveryLabel($d)])->all(),
            default => [],
        };
    }

    /**
     * Human label of the traced subject, e.g. "Material A · Charge K-100".
     */
    public function label(TraceQuery $query): string
    {
        if ($query->type === 'charge') {
            return "Charge {$query->charge}";
        }

        $id = (int) $query->entityId;

        return match ($query->type) {
            'item' => Item::query()->find($id)?->displayName() ?? "#{$id}",
            'product' => Product::query()->find($id)?->name ?? "#{$id}",
            'supplier' => ($s = Supplier::query()->find($id)) ? ($s->shortname ?: $s->company) : "#{$id}",
            'variant' => ($v = Variant::with('product')->find($id)) ? $this->variantLabel($v) : "#{$id}",
            'container' => ($b = StockContainer::query()->with('item', 'lot')->find($id)) ? $this->containerLabel($b) : "#{$id}",
            'batch' => ($p = ProductionBatch::with('product')->find($id)) ? $this->batchLabel($p) : "#{$id}",
            'run' => ($r = Bottle::query()->find($id)) ? $this->runLabel($r) : "#{$id}",
            'delivery' => ($d = Delivery::with('supplier')->find($id)) ? $this->deliveryLabel($d) : "#{$id}",
            default => "#{$id}",
        };
    }

    private function variantLabel(Variant $variant): string
    {
        return sprintf('%s (%dg)', $variant->product?->name ?? 'Produkt', $variant->size);
    }

    private function containerLabel(StockContainer $container): string
    {
        return "{$this->materialName($container)} · Charge {$container->charge}";
    }

    private function batchLabel(ProductionBatch $batch): string
    {
        return ($batch->product?->name ?? 'Ansatz').' · Charge '.($batch->printed_lot_number ?? '—');
    }

    private function runLabel(Bottle $run): string
    {
        return 'Abfüllung #'.$run->id.' · '.($run->date?->format('d.m.Y') ?? '—');
    }

    private function deliveryLabel(Delivery $delivery): string
    {
        $supplier = $delivery->supplier?->shortname ?? $delivery->supplier?->company ?? 'Lieferant';

        return "{$supplier} · ".($delivery->delivered_date?->format('d.m.Y') ?? '—');
    }

    private function materialName(StockContainer $container): string
    {
        return $container->item?->name ?? 'Gebinde';
    }

    private function grams(float|int $grams): string
    {
        return $grams >= 1000 ? Weight::kilos($grams, 1) : Weight::grams($grams);
    }

    /**
     * @return array{label: string, present: bool, url: string|null}
     */
    private function documentRow(Delivery $delivery, string $collection, string $label): array
    {
        $media = $delivery->getFirstMedia($collection);

        return [
            'label' => $label,
            'present' => (bool) $media,
            'url' => $media?->getFullUrl(),
        ];
    }
}

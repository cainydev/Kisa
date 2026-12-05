<?php

namespace App\Mcp\Concerns;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Enums\LocationCode;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockBalance;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Models\StockLocation;
use App\Domain\Stock\Support\Thousandths;
use App\Models\BioInspector;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Variant;
use App\Support\Weight;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Shared lookup helpers so MCP tools can accept the human-friendly identifiers
 * a chatbot user would actually type (a material name, a supplier shortname,
 * an öko-code) instead of forcing numeric IDs. Each resolver returns the model or
 * null; tools turn null into a clear, actionable error message.
 */
trait ResolvesEntities
{
    /**
     * Resolve a raw material by numeric item id, exact name/full name, or
     * fuzzy contains.
     */
    protected function resolveItem(int|string $identifier): ?Item
    {
        if (is_numeric($identifier)) {
            return Item::query()->rawMaterials()->find((int) $identifier);
        }

        $needle = Str::lower(trim((string) $identifier));

        $items = Item::query()->rawMaterials()->get();

        return $items->first(fn (Item $i): bool => in_array($needle, [Str::lower((string) $i->name), Str::lower((string) $i->full_name)], true))
            ?? $items->first(fn (Item $i): bool => str_contains(Str::lower((string) $i->name), $needle) || str_contains(Str::lower((string) $i->full_name), $needle));
    }

    /**
     * Resolve a packaging item by numeric id, exact name/full name, or fuzzy contains.
     */
    protected function resolvePackaging(int|string $identifier): ?Item
    {
        if (is_numeric($identifier)) {
            return Item::query()->packaging()->find((int) $identifier);
        }

        $needle = Str::lower(trim((string) $identifier));

        $items = Item::query()->packaging()->get();

        return $items->first(fn (Item $i): bool => in_array($needle, [Str::lower((string) $i->name), Str::lower((string) $i->full_name)], true))
            ?? $items->first(fn (Item $i): bool => str_contains(Str::lower((string) $i->name), $needle) || str_contains(Str::lower((string) $i->full_name), $needle));
    }

    /**
     * Resolve any item our ledger stocks: a raw material first, then packaging.
     */
    protected function resolveStockItem(int|string $identifier): ?Item
    {
        if (is_numeric($identifier)) {
            return Item::query()->stockable()->find((int) $identifier);
        }

        return $this->resolveItem($identifier) ?? $this->resolvePackaging($identifier);
    }

    /**
     * Resolve a supplier lot by its id, or by its lot number (optionally of
     * one material). A number shared by several materials or suppliers is
     * ambiguous.
     *
     * @param  array{lot_id?: int|string|null, charge?: string|null}  $spec
     *
     * @throws DomainException when nothing or more than one lot matches
     */
    protected function resolveLot(array $spec, ?int $itemId = null): Lot
    {
        if (filled($spec['lot_id'] ?? null)) {
            return Lot::query()->with(['item', 'supplier'])->find((int) $spec['lot_id'])
                ?? throw new DomainException("Keine Charge mit der ID {$spec['lot_id']}.");
        }

        if (blank($spec['charge'] ?? null)) {
            throw new DomainException('Gib eine Charge an: lot_id oder charge.');
        }

        $charge = trim((string) $spec['charge']);

        $lots = Lot::query()
            ->with(['item', 'supplier'])
            ->whereRaw('LOWER(supplier_lot_number) = ?', [mb_strtolower($charge)])
            ->when($itemId !== null, fn ($query) => $query->where('item_id', $itemId))
            ->orderBy('id')
            ->get();

        if ($lots->isEmpty()) {
            throw new DomainException("Keine Charge „{$charge}“".($itemId !== null ? ' für diesen Rohstoff' : '').'.');
        }

        if ($lots->count() > 1) {
            throw new DomainException("Charge „{$charge}“ ist mehrdeutig, wähle per lot_id oder item: "
                .$lots->map(fn (Lot $lot): string => "#{$lot->id} ({$lot->item?->name}, ".($lot->supplier?->shortname ?? '—').')')->implode(', ').'.');
        }

        return $lots->first();
    }

    /**
     * Resolve a supplier by numeric id, exact shortname/company, or fuzzy contains.
     */
    protected function resolveSupplier(int|string $identifier): ?Supplier
    {
        if (is_numeric($identifier)) {
            return Supplier::find((int) $identifier);
        }

        $needle = Str::lower(trim((string) $identifier));

        $suppliers = Supplier::query()->get();

        return $suppliers->first(fn (Supplier $s): bool => in_array($needle, [Str::lower((string) $s->shortname), Str::lower((string) $s->company)], true))
            ?? $suppliers->first(fn (Supplier $s): bool => str_contains(Str::lower((string) $s->shortname), $needle) || str_contains(Str::lower((string) $s->company), $needle));
    }

    /**
     * Resolve a product by numeric id, exact name, or fuzzy contains.
     */
    protected function resolveProduct(int|string $identifier): ?Product
    {
        if (is_numeric($identifier)) {
            return Product::find((int) $identifier);
        }

        $needle = Str::lower(trim((string) $identifier));

        $products = Product::query()->get();

        return $products->first(fn (Product $p): bool => Str::lower((string) $p->name) === $needle)
            ?? $products->first(fn (Product $p): bool => str_contains(Str::lower((string) $p->name), $needle));
    }

    /**
     * Resolve a control body (BioInspector) by its öko-code (label) or company.
     */
    protected function resolveBioInspector(string $identifier): ?BioInspector
    {
        $needle = Str::lower(trim($identifier));

        $inspectors = BioInspector::query()->get();

        return $inspectors->first(fn (BioInspector $b): bool => Str::lower((string) $b->label) === $needle)
            ?? $inspectors->first(fn (BioInspector $b): bool => str_contains(Str::lower((string) $b->company), $needle));
    }

    /**
     * Resolve a variant from the identifiers a person would say: a variant id,
     * a SKU, or a product name plus fill size in grams.
     *
     * @param  array{variant_id?: int|string|null, sku?: string|null, product?: string|null, size_grams?: int|float|string|null}  $spec
     *
     * @throws DomainException when nothing or more than one variant matches
     */
    protected function resolveVariant(array $spec): Variant
    {
        if (filled($spec['variant_id'] ?? null)) {
            return Variant::find((int) $spec['variant_id'])
                ?? throw new DomainException("Keine Variante mit der ID {$spec['variant_id']}.");
        }

        if (filled($spec['sku'] ?? null)) {
            $sku = trim((string) $spec['sku']);

            return Variant::query()->whereRaw('LOWER(sku) = ?', [mb_strtolower($sku)])->first()
                ?? throw new DomainException("Keine Variante mit der SKU „{$sku}“.");
        }

        if (blank($spec['product'] ?? null)) {
            throw new DomainException('Gib eine Variante an: variant_id, sku, oder product mit size_grams.');
        }

        $product = $this->resolveProduct((string) $spec['product'])
            ?? throw new DomainException("Kein Produkt passend zu „{$spec['product']}“.");

        $variants = $product->variants()->get();

        if (filled($spec['size_grams'] ?? null)) {
            $variants = $variants->filter(fn (Variant $variant): bool => (float) $variant->size === (float) $spec['size_grams']);
        }

        if ($variants->count() === 1) {
            return $variants->first();
        }

        $sizes = $product->variants()->orderBy('size')->get()
            ->map(fn (Variant $variant): string => "{$variant->size} g (SKU ".($variant->sku ?? '—').", ID {$variant->id})")
            ->implode(', ');

        throw new DomainException($variants->isEmpty()
            ? "{$product->name} hat keine Variante mit ".($spec['size_grams'] ?? '?')." g. Vorhanden: {$sizes}."
            : "{$product->name} hat mehrere Varianten, gib size_grams an: {$sizes}.");
    }

    /**
     * Resolve the containers meant by a container id or a lot number. A lot
     * number with several open containers is ambiguous unless every one of
     * them is wanted, so the caller decides via $allowMany.
     *
     * @param  array{container_id?: int|string|null, charge?: string|null}  $spec
     * @return Collection<int, StockContainer>
     *
     * @throws DomainException when nothing matches, or a lot number is ambiguous
     */
    protected function resolveContainers(array $spec, ?int $itemId = null, bool $allowMany = false): Collection
    {
        if (filled($spec['container_id'] ?? null)) {
            $container = StockContainer::with('lot')->open()->find((int) $spec['container_id'])
                ?? throw new DomainException("Kein offenes Gebinde mit der ID {$spec['container_id']}.");

            if ($itemId !== null && $container->item_id !== $itemId) {
                throw new DomainException("Gebinde #{$container->id} enthält einen anderen Rohstoff.");
            }

            return collect([$container]);
        }

        if (blank($spec['charge'] ?? null)) {
            throw new DomainException('Gib ein Gebinde an: container_id oder charge.');
        }

        $charge = trim((string) $spec['charge']);

        $containers = StockContainer::with('lot')
            ->open()
            ->when($itemId !== null, fn ($query) => $query->where('item_id', $itemId))
            ->whereHas('lot', fn ($lot) => $lot->whereRaw('LOWER(supplier_lot_number) = ?', [mb_strtolower($charge)]))
            ->orderBy('id')
            ->get();

        if ($containers->isEmpty()) {
            throw new DomainException("Kein offenes Gebinde mit der Charge „{$charge}“".($itemId !== null ? ' für diesen Rohstoff' : '').'.');
        }

        if ($containers->count() > 1 && ! $allowMany) {
            $remaining = $this->warehouseRemaining($containers);

            throw new DomainException("Charge „{$charge}“ hat mehrere offene Gebinde, wähle per container_id: "
                .$containers->map(fn (StockContainer $container): string => "#{$container->id} (".Weight::exact($remaining[$container->id] ?? 0).' frei)')->implode(', ').'.');
        }

        return $containers;
    }

    /**
     * Unrestricted warehouse stock per container, in thousandths.
     *
     * @param  Collection<int, StockContainer>  $containers
     * @return array<int, int>
     */
    protected function warehouseRemaining(Collection $containers): array
    {
        return StockBalance::query()
            ->where('location_id', StockLocation::byCode(LocationCode::Warehouse)->id)
            ->whereIn('container_id', $containers->pluck('id'))
            ->get(['container_id', 'quantity_on_hand'])
            ->mapWithKeys(fn (StockBalance $balance): array => [$balance->container_id => Thousandths::parse($balance->getRawOriginal('quantity_on_hand'))])
            ->all();
    }
}

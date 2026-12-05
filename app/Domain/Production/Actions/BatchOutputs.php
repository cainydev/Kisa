<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Models\BatchOutput;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\LegacyBottlingBridge;
use App\Domain\Stock\Support\Thousandths;
use App\Models\Product;
use App\Models\Variant;
use DomainException;
use Illuminate\Support\Collection;

/**
 * Validation and creation of batch outputs, shared by the batch actions.
 */
final class BatchOutputs
{
    /**
     * @param  list<BatchOutputInput>  $outputs
     * @return Collection<int, Variant> the referenced variants, keyed by id
     */
    public static function validated(Product $product, array $outputs): Collection
    {
        if ($outputs === []) {
            throw new DomainException('Ein Ansatz braucht mindestens eine Position.');
        }

        $variants = Variant::query()->whereKey(array_map(fn (BatchOutputInput $output): int => $output->variantId, $outputs))->get()->keyBy('id');

        foreach ($outputs as $output) {
            if ($output->quantity <= 0) {
                throw new DomainException("Die Stückzahl muss positiv sein, nicht {$output->quantity}.");
            }

            if ($variants->get($output->variantId)?->product_id !== $product->id) {
                throw new DomainException("Variante #{$output->variantId} gehört nicht zum Produkt {$product->name}.");
            }
        }

        return $variants;
    }

    public static function add(ProductionBatch $batch, Variant $variant, int $quantity, LegacyBottlingBridge $bridge): BatchOutput
    {
        $position = $bridge->createPosition($batch->bottle, $variant, $quantity);

        return $batch->outputs()->create([
            'item_id' => $variant->item_id,
            'variant_id' => $variant->id,
            'legacy_bottle_position_id' => $position->id,
            'quantity' => $quantity,
            'unit_fill_weight' => Thousandths::format(Thousandths::parse((int) $variant->size)),
        ]);
    }
}

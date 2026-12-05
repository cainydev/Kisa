<?php

namespace App\Domain\Production\Actions;

use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Production\Enums\BatchStatus;
use App\Domain\Production\Models\ProductionBatch;
use App\Domain\Production\Services\LegacyBottlingBridge;
use App\Models\Bottle;
use App\Models\Product;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Open a draft batch of one product in a production run.
 */
class CreateProductionBatch
{
    public function __construct(private LegacyBottlingBridge $bridge) {}

    /**
     * @param  list<BatchOutputInput>  $outputs
     *
     * @throws DomainException when there are no outputs, a quantity is not positive, or a variant belongs to another product
     */
    public function execute(Bottle $bottle, Product $product, array $outputs, ?string $note = null): ProductionBatch
    {
        $variants = BatchOutputs::validated($product, $outputs);

        return DB::transaction(function () use ($bottle, $product, $outputs, $variants, $note): ProductionBatch {
            $batch = ProductionBatch::create([
                'bottle_id' => $bottle->id,
                'product_id' => $product->id,
                'recipe_version_id' => $product->activeRecipeVersion()->value('recipe_versions.id'),
                'status' => BatchStatus::Draft,
                'note' => $note,
            ]);

            foreach ($outputs as $input) {
                BatchOutputs::add($batch, $variants->get($input->variantId), $input->quantity, $this->bridge);
            }

            return $batch->load(['outputs.variant', 'recipeVersion.lines']);
        });
    }
}

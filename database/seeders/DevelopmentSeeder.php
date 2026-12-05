<?php

namespace Database\Seeders;

use App\Domain\Catalog\Actions\PublishRecipeVersion;
use App\Domain\Catalog\DTOs\RecipeLineInput;
use App\Domain\Catalog\Models\Item;
use App\Domain\Production\Actions\AllocateContainersToBatch;
use App\Domain\Production\Actions\ConfirmBatch;
use App\Domain\Production\Actions\CreateProductionBatch;
use App\Domain\Production\Actions\PostProductionBatch;
use App\Domain\Production\DTOs\AllocationInput;
use App\Domain\Production\DTOs\BatchOutputInput;
use App\Domain\Stock\Actions\ReceiveDelivery;
use App\Domain\Stock\DTOs\ReceivedContainerInput;
use App\Models\BioInspector;
use App\Models\Bottle;
use App\Models\Certificate;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Generic sample data built through the domain actions: two certified
 * suppliers, four raw materials received into the warehouse, a blend and a
 * single-material product with published recipes, and one posted batch.
 */
class DevelopmentSeeder extends Seeder
{
    public function run(): void
    {
        $operator = User::query()->firstOrFail();

        $blendType = ProductType::create(['name' => 'Mischung', 'compound' => true]);
        $singleType = ProductType::create(['name' => 'Einzelrohstoff', 'compound' => false]);

        $controlBody = BioInspector::create(['company' => 'Sample Control Body', 'label' => 'DE-ÖKO-000', 'country' => 'DE']);

        $suppliers = collect(['Alpha Supply', 'Beta Trading'])->map(function (string $name) use ($controlBody): Supplier {
            $supplier = Supplier::create(['company' => "{$name} GmbH", 'shortname' => $name]);

            Certificate::create([
                'supplier_id' => $supplier->id,
                'bio_inspector_id' => $controlBody->id,
                'certificate_number' => 'CERT-'.strtoupper(substr($name, 0, 3)).'-001',
                'valid_from' => now()->subYear()->toDateString(),
                'valid_until' => now()->addYear()->toDateString(),
                'issued_at' => now()->subYear()->toDateString(),
            ]);

            return $supplier;
        });

        $materials = collect(['Material A', 'Material B', 'Material C', 'Material D'])
            ->map(fn (string $name, int $index): Item => Item::createRawMaterial($name, "{$name} geschnitten", $suppliers[$index % 2]->id));

        $delivery = app(ReceiveDelivery::class)->execute(
            supplierId: $suppliers[0]->id,
            deliveredDate: CarbonImmutable::today()->subMonth(),
            bioInspection: ['approved' => true, 'certificateValid' => true, 'goodsMatchValidity' => true],
            containers: $materials->map(fn (Item $item, int $index): ReceivedContainerInput => new ReceivedContainerInput(
                itemId: $item->id,
                charge: 'L-'.(1000 + $index),
                quantity: 5000,
                specification: 'geschnitten',
            ))->all(),
            recipientUserId: $operator->id,
        );

        $blend = $this->product('Blend A', $blendType, [$materials[0]->id => 60, $materials[1]->id => 40], [100, 250]);
        $this->product('Product C', $singleType, [$materials[2]->id => 100], [50, 100]);

        $run = Bottle::create(['user_id' => $operator->id, 'date' => today(), 'note' => '']);
        $batch = app(CreateProductionBatch::class)->execute($run, $blend, [new BatchOutputInput($blend->variants->first()->id, 10)]);

        foreach ($delivery->containers->whereIn('item_id', [$materials[0]->id, $materials[1]->id]) as $container) {
            app(AllocateContainersToBatch::class)->execute($batch, $container->item_id, [
                new AllocationInput($container->id, $container->item_id === $materials[0]->id ? 600 : 400),
            ]);
        }

        app(ConfirmBatch::class)->execute($batch);
        app(PostProductionBatch::class)->execute($batch->fresh(), $operator);
    }

    /**
     * @param  array<int, float>  $recipe  item id => percentage
     * @param  list<int>  $sizes
     */
    private function product(string $name, ProductType $type, array $recipe, array $sizes): Product
    {
        $product = Product::create(['name' => $name, 'product_type_id' => $type->id]);

        app(PublishRecipeVersion::class)->execute($product, collect($recipe)
            ->map(fn (float|int $percentage, int $itemId): RecipeLineInput => new RecipeLineInput($itemId, $percentage))
            ->values()
            ->all());

        foreach ($sizes as $size) {
            Variant::createQuietly([
                'item_id' => Item::createFinishedGood("{$name} {$size} g")->id,
                'product_id' => $product->id,
                'sku' => strtoupper(str_replace(' ', '-', $name))."-{$size}",
                'size' => $size,
            ]);
        }

        return $product->fresh('variants');
    }
}

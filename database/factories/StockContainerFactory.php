<?php

namespace Database\Factories;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Enums\ContainerStatus;
use App\Domain\Stock\Models\Lot;
use App\Domain\Stock\Models\StockContainer;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A container record only: no stock is booked. Receive containers through
 * ReceiveDelivery when a test needs ledger stock.
 *
 * @extends Factory<StockContainer>
 */
class StockContainerFactory extends Factory
{
    protected $model = StockContainer::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $bio = $this->faker->boolean(90);

        return [
            'item_id' => Item::factory(),
            'lot_id' => fn (array $attributes): int => Lot::resolveFor(
                itemId: $attributes['item_id'],
                supplierId: Supplier::factory()->create()->id,
                supplierLotNumber: $attributes['charge'],
                isOrganic: $attributes['bio'],
            )->id,
            'charge' => $this->faker->unique()->bothify('L-#####'),
            'bio' => $bio,
            'initial_quantity' => $this->faker->randomElement(['2000.000', '5000.000', '10000.000']),
            'status' => ContainerStatus::Open,
            'specification' => ($bio ? 'Bio ' : '').$this->faker->randomElement(['geschnitten', 'ganz', 'gerebelt']),
            'bestbefore' => $this->faker->dateTimeBetween('+1 month', '+2 years')->format('Y-m-d'),
        ];
    }
}

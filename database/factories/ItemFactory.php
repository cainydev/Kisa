<?php

namespace Database\Factories;

use App\Domain\Catalog\Enums\ItemType;
use App\Domain\Catalog\Enums\StockSource;
use App\Domain\Catalog\Enums\UnitOfMeasure;
use App\Domain\Catalog\Models\Item;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Raw materials by default; finishedGood() for sellable items.
 *
 * @extends Factory<Item>
 */
class ItemFactory extends Factory
{
    protected $model = Item::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = 'Material '.$this->faker->unique()->bothify('??-###');

        return [
            'name' => $name,
            'full_name' => "{$name} geschnitten",
            'type' => ItemType::RawMaterial,
            'base_unit' => UnitOfMeasure::Gram,
            'stock_source' => StockSource::Ledger,
            'is_lot_tracked' => true,
            'is_container_tracked' => true,
        ];
    }

    public function finishedGood(): static
    {
        return $this->state(fn (): array => [
            'name' => 'Product '.$this->faker->unique()->bothify('??-###').' 100 g',
            'full_name' => null,
            'type' => ItemType::FinishedGood,
            'base_unit' => UnitOfMeasure::Piece,
            'stock_source' => StockSource::External,
            'is_lot_tracked' => false,
            'is_container_tracked' => false,
        ]);
    }
}

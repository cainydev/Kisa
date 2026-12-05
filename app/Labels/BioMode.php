<?php

namespace App\Labels;

use App\Domain\Catalog\Models\Item;
use App\Domain\Stock\Models\StockContainer;
use App\Domain\Stock\Services\StockQuery;

enum BioMode: string
{
    /** No bio claim — every ingredient is non-bio. */
    case None = 'none';

    /** All ingredients are certified bio (asterisk + footnote, EU leaf, DE-ÖKO-039). */
    case Bio = 'bio';

    /**
     * Derive bio status per material at render time by inspecting its open
     * containers (ones with at least the configured remaining grams).
     */
    case FromStock = 'from_stock';

    /** Threshold (in grams) below which a container is ignored when checking stock. */
    public const STOCK_MIN_REMAINING_GRAMS = 100.0;

    /**
     * Whether the given material counts as bio under this mode. For the
     * `from_stock` mode all currently-stocked containers must be bio for the
     * material to be considered bio (conservative — one non-bio container
     * flips it).
     */
    public function materialIsBio(Item $material): bool
    {
        return match ($this) {
            self::None => false,
            self::Bio => true,
            self::FromStock => self::stockIsAllBio($material),
        };
    }

    /**
     * @return array<string, string> Map of value => human label, for the UI dropdown.
     */
    public static function options(): array
    {
        return [
            self::None->value => 'Nicht Bio',
            self::FromStock->value => 'Bestand prüfen',
            self::Bio->value => 'Bio',
        ];
    }

    private static function stockIsAllBio(Item $material): bool
    {
        $containers = StockContainer::query()->where('item_id', $material->id)->open()->get();
        $remaining = app(StockQuery::class)->onHandByContainer($containers->modelKeys());
        $relevant = $containers->filter(fn (StockContainer $container): bool => $remaining->get($container->id, 0.0) >= self::STOCK_MIN_REMAINING_GRAMS);

        if ($relevant->isEmpty()) {
            return false;
        }

        return $relevant->every(fn (StockContainer $container): bool => (bool) $container->bio);
    }
}

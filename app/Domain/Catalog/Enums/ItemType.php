<?php

namespace App\Domain\Catalog\Enums;

/**
 * What kind of thing an Item is: a raw material that goes into production, a
 * finished good that is sold, packaging, or an intermediate (e.g. a premix).
 */
enum ItemType: string
{
    case RawMaterial = 'raw_material';
    case FinishedGood = 'finished_good';
    case Packaging = 'packaging';
    case Intermediate = 'intermediate';

    public function label(): string
    {
        return match ($this) {
            self::RawMaterial => 'Rohstoff',
            self::FinishedGood => 'Endprodukt',
            self::Packaging => 'Verpackung',
            self::Intermediate => 'Zwischenprodukt',
        };
    }
}

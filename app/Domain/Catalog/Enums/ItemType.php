<?php

namespace App\Domain\Catalog\Enums;

/**
 * What kind of thing an Item is: a raw herb, a sellable variant, packaging
 * material, or an intermediate (e.g. a pre-mixed blend).
 */
enum ItemType: string
{
    case Herb = 'herb';
    case Variant = 'variant';
    case Packaging = 'packaging';
    case Intermediate = 'intermediate';
}

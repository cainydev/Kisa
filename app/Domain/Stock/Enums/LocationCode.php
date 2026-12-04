<?php

namespace App\Domain\Stock\Enums;

/**
 * The canonical stock locations. Warehouse and quarantine hold physical
 * stock; the others are virtual counterparts that make every movement a
 * balanced double entry.
 */
enum LocationCode: string
{
    case Warehouse = 'warehouse';
    case Quarantine = 'quarantine';
    case Supplier = 'supplier';
    case Production = 'production';
    case Scrap = 'scrap';
    case Adjustment = 'adjustment';
}

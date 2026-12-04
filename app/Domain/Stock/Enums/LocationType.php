<?php

namespace App\Domain\Stock\Enums;

/**
 * Internal locations hold real, never-negative stock; virtual locations are
 * the other side of receipts, consumption, losses and corrections.
 */
enum LocationType: string
{
    case Internal = 'internal';
    case Virtual = 'virtual';
}

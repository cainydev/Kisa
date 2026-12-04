<?php

namespace App\Domain\Catalog\Enums;

/**
 * Where an Item's stock figure is authoritative: our own ledger, or an
 * external system (Billbee for sellable variants).
 */
enum StockSource: string
{
    case Ledger = 'ledger';
    case External = 'external';
}

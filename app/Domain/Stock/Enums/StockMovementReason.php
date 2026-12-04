<?php

namespace App\Domain\Stock\Enums;

/**
 * Why stock was lost or corrected. The last group explains differences the
 * historical backfill had to book to reconcile legacy data.
 */
enum StockMovementReason: string
{
    case FillVariance = 'fill_variance';
    case Moisture = 'moisture';
    case Spillage = 'spillage';
    case Sample = 'sample';
    case Expired = 'expired';
    case Discard = 'discard';
    case InventoryCount = 'inventory_count';
    case DiscardRounding = 'discard_rounding';
    case DerivedAmountDrift = 'derived_amount_drift';
    case UnattributedDraw = 'unattributed_draw';
    case UnrecordedDiscard = 'unrecorded_discard';
    case Reversal = 'reversal';
}

<?php

namespace App\Domain\Stock\Enums;

enum StockDocumentType: string
{
    case Receipt = 'receipt';
    case ProductionIssue = 'production_issue';
    case ProductionReceipt = 'production_receipt';
    case Loss = 'loss';
    case Adjustment = 'adjustment';
    case Transfer = 'transfer';
    case Reversal = 'reversal';

    /**
     * Losses and corrections must say why stock appeared or vanished.
     */
    public function requiresReason(): bool
    {
        return match ($this) {
            self::Loss, self::Adjustment => true,
            default => false,
        };
    }
}

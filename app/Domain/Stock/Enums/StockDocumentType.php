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

    public function label(): string
    {
        return match ($this) {
            self::Receipt => 'Eingang',
            self::ProductionIssue => 'Verbrauch',
            self::ProductionReceipt => 'Produktionseingang',
            self::Loss => 'Verlust',
            self::Adjustment => 'Korrektur',
            self::Transfer => 'Umbuchung',
            self::Reversal => 'Storno',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Receipt, self::ProductionReceipt => 'success',
            self::ProductionIssue => 'info',
            self::Loss => 'danger',
            self::Adjustment => 'warning',
            self::Transfer, self::Reversal => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $type): array => [$type->value => $type->label()])->all();
    }
}

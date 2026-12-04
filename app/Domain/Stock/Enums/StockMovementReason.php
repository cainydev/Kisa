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

    public function label(): string
    {
        return match ($this) {
            self::FillVariance => 'Abfüllschwund',
            self::Moisture => 'Feuchtigkeitsverlust',
            self::Spillage => 'Verschüttet',
            self::Sample => 'Probe / Muster',
            self::Expired => 'MHD abgelaufen',
            self::Discard => 'Entsorgt',
            self::InventoryCount => 'Inventur',
            self::DiscardRounding => 'Rundung beim Entsorgen',
            self::DerivedAmountDrift => 'Abweichung der Entnahmemenge',
            self::UnattributedDraw => 'Nicht zugeordnete Entnahme',
            self::UnrecordedDiscard => 'Nicht erfasste Entsorgung',
            self::Reversal => 'Storno',
        };
    }

    /**
     * @param  list<self>  $reasons
     * @return array<string, string>
     */
    public static function options(array $reasons): array
    {
        return collect($reasons)->mapWithKeys(fn (self $reason): array => [$reason->value => $reason->label()])->all();
    }
}

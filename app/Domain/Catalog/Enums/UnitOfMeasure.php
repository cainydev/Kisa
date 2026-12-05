<?php

namespace App\Domain\Catalog\Enums;

use Illuminate\Support\Number;

/**
 * The base unit an Item is counted in.
 */
enum UnitOfMeasure: string
{
    case Gram = 'gram';
    case Piece = 'piece';

    public function symbol(): string
    {
        return match ($this) {
            self::Gram => 'g',
            self::Piece => 'Stk.',
        };
    }

    /**
     * A quantity in this unit for display: grams with up to one decimal,
     * pieces as whole numbers ("1.250 g", "300 Stk."). Signed adds "+" to
     * positive figures; negatives always carry a typographic minus.
     */
    public function format(int|float $quantity, bool $signed = false): string
    {
        $precision = $this === self::Piece ? 0 : 1;
        $rounded = round($quantity, $precision);
        $sign = match (true) {
            $rounded < 0 => '−',
            $signed && $rounded > 0 => '+',
            default => '',
        };

        return $sign.Number::format(abs($rounded), maxPrecision: $precision, locale: app()->getLocale()).' '.$this->symbol();
    }
}

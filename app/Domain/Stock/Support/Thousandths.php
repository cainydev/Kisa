<?php

namespace App\Domain\Stock\Support;

use InvalidArgumentException;

/**
 * Exact fixed-point arithmetic for DECIMAL(12,3) quantities: values are held
 * as integer thousandths, so 0.1 + 0.2 is exactly 0.3 and nothing drifts.
 */
final class Thousandths
{
    public const SCALE = 1000;

    /**
     * Parse a quantity into integer thousandths, rounding half away from zero
     * past the third decimal. Floats (e.g. SQLite REAL reads) are formatted to
     * three decimals first.
     */
    public static function parse(int|float|string $value): int
    {
        if (is_int($value)) {
            return $value * self::SCALE;
        }

        if (is_float($value)) {
            $value = number_format($value, 3, '.', '');
        }

        $value = trim($value);

        if (preg_match('/^([+-])?(\d*)(?:\.(\d*))?$/', $value, $parts) !== 1 || ($parts[2] === '' && ($parts[3] ?? '') === '')) {
            throw new InvalidArgumentException("\"{$value}\" is not a decimal quantity.");
        }

        $fraction = $parts[3] ?? '';

        if (strlen($fraction) > 3) {
            return self::parse(round((float) $value, 3));
        }

        $magnitude = (int) ($parts[2] === '' ? '0' : $parts[2]) * self::SCALE
            + (int) str_pad($fraction, 3, '0');

        return ($parts[1] ?? '') === '-' ? -$magnitude : $magnitude;
    }

    /**
     * Format integer thousandths as a DECIMAL(12,3) string, e.g. 125500 → "125.500".
     */
    public static function format(int $thousandths): string
    {
        $sign = $thousandths < 0 ? '-' : '';
        $absolute = abs($thousandths);

        return $sign.intdiv($absolute, self::SCALE).'.'.str_pad((string) ($absolute % self::SCALE), 3, '0', STR_PAD_LEFT);
    }
}

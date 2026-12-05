<?php

namespace App\Domain\Stock\Enums;

/**
 * Usage status of a supplier lot. Only unrestricted stock may be consumed.
 */
enum LotStatus: string
{
    case QualityInspection = 'quality_inspection';
    case Unrestricted = 'unrestricted';
    case Blocked = 'blocked';

    public function canConsume(): bool
    {
        return $this === self::Unrestricted;
    }

    public function label(): string
    {
        return match ($this) {
            self::QualityInspection => 'In Prüfung',
            self::Unrestricted => 'Frei',
            self::Blocked => 'Gesperrt',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::QualityInspection => 'warning',
            self::Unrestricted => 'success',
            self::Blocked => 'danger',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])->all();
    }
}

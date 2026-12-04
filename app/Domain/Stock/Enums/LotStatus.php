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
}

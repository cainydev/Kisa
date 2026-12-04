<?php

namespace App\Domain\Catalog\Enums;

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
}

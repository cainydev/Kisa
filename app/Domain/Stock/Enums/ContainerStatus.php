<?php

namespace App\Domain\Stock\Enums;

/**
 * Lifecycle of a stock container: open while it may hold stock, empty once
 * used up, closed once its remainder was written off.
 */
enum ContainerStatus: string
{
    case Open = 'open';
    case Empty = 'empty';
    case Closed = 'closed';

    public function isOpen(): bool
    {
        return $this === self::Open;
    }

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Aktiv',
            self::Empty => 'Leer',
            self::Closed => 'Entsorgt',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Open => 'success',
            self::Empty => 'gray',
            self::Closed => 'danger',
        };
    }
}

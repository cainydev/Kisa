<?php

namespace App\Domain\Production\Enums;

/**
 * Lifecycle of a production batch:
 * Draft → Confirmed → InProgress → Posted (→ Reversed), or Cancelled before posting.
 */
enum BatchStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case InProgress = 'in_progress';
    case Posted = 'posted';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';

    public function isMutable(): bool
    {
        return in_array($this, [self::Draft, self::Confirmed, self::InProgress], true);
    }

    public function isFinalized(): bool
    {
        return in_array($this, [self::Posted, self::Reversed], true);
    }

    public function canAllocate(): bool
    {
        return $this->isMutable();
    }

    public function canPost(): bool
    {
        return in_array($this, [self::Confirmed, self::InProgress], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => 'Entwurf',
            self::Confirmed => 'Bestätigt',
            self::InProgress => 'In Arbeit',
            self::Posted => 'Gebucht',
            self::Cancelled => 'Abgebrochen',
            self::Reversed => 'Storniert',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Confirmed => 'info',
            self::InProgress => 'warning',
            self::Posted => 'success',
            self::Cancelled, self::Reversed => 'danger',
        };
    }
}

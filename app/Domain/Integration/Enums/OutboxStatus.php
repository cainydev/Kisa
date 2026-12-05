<?php

namespace App\Domain\Integration\Enums;

/**
 * Where a message to an external system stands. A message that may already
 * have arrived is never resent on its own: it waits for review instead.
 */
enum OutboxStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case NeedsReview = 'needs_review';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Wartet',
            self::Processing => 'Wird gesendet',
            self::Succeeded => 'Übertragen',
            self::Failed => 'Fehlgeschlagen',
            self::NeedsReview => 'Prüfen',
        };
    }

    /**
     * Nothing more happens on its own: delivered, given up, or waiting for review.
     */
    public function isTerminal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::NeedsReview], true);
    }

    /**
     * Queued or on its way.
     */
    public function isActive(): bool
    {
        return in_array($this, [self::Pending, self::Processing], true);
    }

    /**
     * Known not to have arrived, so sending again is safe.
     */
    public function canRetry(): bool
    {
        return $this === self::Failed;
    }
}

<?php

namespace App\Domain\Stock\Actions;

/**
 * Appends timestamped entries to a lot's free-text notes.
 */
final class LotNotes
{
    public static function append(?string $notes, string $event, string $text): string
    {
        $entry = '['.now()->format('Y-m-d H:i')."] {$event}: ".trim($text);

        return filled($notes) ? $notes."\n".$entry : $entry;
    }
}

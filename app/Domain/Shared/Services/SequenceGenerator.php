<?php

namespace App\Domain\Shared\Services;

use App\Domain\Shared\Models\NumberSequence;
use Illuminate\Support\Facades\DB;

/**
 * Issues gap-free, strictly increasing numbers per key. The row lock makes
 * concurrent callers queue up instead of handing out the same number twice.
 */
class SequenceGenerator
{
    public function next(string $key): int
    {
        return DB::transaction(function () use ($key): int {
            $now = now();

            DB::table('number_sequences')->insertOrIgnore([
                'key' => $key,
                'last_value' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $sequence = NumberSequence::query()->whereKey($key)->lockForUpdate()->firstOrFail();
            $sequence->last_value++;
            $sequence->save();

            return $sequence->last_value;
        });
    }

    /**
     * The next value with a prefix, optionally zero-padded:
     * ('stock_doc:2026', 'DOC-2026-', 6) → 'DOC-2026-000001'.
     */
    public function nextFormatted(string $key, string $prefix = '', int $pad = 0): string
    {
        return $prefix.str_pad((string) $this->next($key), $pad, '0', STR_PAD_LEFT);
    }
}

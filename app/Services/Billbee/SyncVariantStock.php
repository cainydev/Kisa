<?php

namespace App\Services\Billbee;

use App\Models\Variant;

/**
 * The one writer of a variant's cached Billbee stock. Every sync stamps when
 * the figure was taken, so readers can tell how fresh it is.
 */
class SyncVariantStock
{
    public function apply(
        Variant $variant,
        int|float|string|null $stock,
        int|string|null $billbeeId = null,
        ?string $ean = null,
    ): Variant {
        $variant->forceFill([
            'stock' => (int) round((float) ($stock ?? 0)),
            'stock_synced_at' => now(),
            ...($billbeeId !== null ? ['billbee_id' => $billbeeId] : []),
            ...($ean !== null ? ['ean' => $ean] : []),
        ])->save();

        return $variant;
    }
}

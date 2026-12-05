<?php

namespace App\Services\Billbee;

use App\Facades\Billbee;
use App\Models\Variant;
use BillbeeDe\BillbeeAPI\Exception\BillbeeException;
use BillbeeDe\BillbeeAPI\Model\Product;
use BillbeeDe\BillbeeAPI\Type\ProductLookupBy;

/**
 * Finds the Billbee product behind a variant: by its stored Billbee id, or by
 * SKU, remembering the id once found that way.
 */
class BillbeeProductLookup
{
    /**
     * @throws BillbeeException on transport, rate-limit or API errors
     */
    public function forVariant(Variant $variant): ?Product
    {
        if (filled($variant->billbee_id)) {
            $product = $this->byId($variant->billbee_id);

            if ($product !== null) {
                return $product;
            }
        }

        if (blank($variant->sku)) {
            return null;
        }

        $product = $this->bySku($variant->sku);

        if ($product?->id !== null && (string) $variant->billbee_id !== (string) $product->id) {
            $variant->forceFill(['billbee_id' => $product->id])->saveQuietly();
        }

        return $product;
    }

    /**
     * @throws BillbeeException on transport, rate-limit or API errors
     */
    public function byId(int|string $productId): ?Product
    {
        return Billbee::products()->findOrNull($productId);
    }

    /**
     * @throws BillbeeException on transport, rate-limit or API errors
     */
    public function bySku(string $sku): ?Product
    {
        return Billbee::products()->findOrNull($sku, ProductLookupBy::SKU);
    }
}

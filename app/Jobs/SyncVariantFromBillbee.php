<?php

namespace App\Jobs;

use App\Models\Variant;
use App\Services\Billbee\BillbeeProductLookup;
use App\Services\Billbee\SyncVariantStock;
use BillbeeDe\BillbeeAPI\Exception\RateLimitException;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fills a new variant's Billbee id, SKU, EAN and stock from Billbee, after the
 * variant was saved, instead of calling Billbee while it is being created.
 */
class SyncVariantFromBillbee implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $variantId) {}

    public function retryUntil(): CarbonInterface
    {
        return now()->addHours(6);
    }

    public function handle(BillbeeProductLookup $lookup, SyncVariantStock $syncStock): void
    {
        $variant = Variant::find($this->variantId);

        if ($variant === null) {
            return;
        }

        try {
            $product = $lookup->forVariant($variant);
        } catch (RateLimitException $e) {
            $this->release(max(1, (int) ($e->retryAfter ?? 5)));

            return;
        } catch (Throwable $e) {
            Log::warning("Billbee data for variant {$variant->id} could not be loaded: {$e->getMessage()}");

            return;
        }

        if ($product === null) {
            Log::info("No Billbee product found for variant {$variant->id}.");

            return;
        }

        if (filled($product->sku) && $product->sku !== $variant->sku) {
            $variant->forceFill(['sku' => $product->sku]);
        }

        $syncStock->apply($variant, $product->stockCurrent, $product->id, $product->ean);
    }
}

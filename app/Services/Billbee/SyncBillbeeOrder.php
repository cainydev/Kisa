<?php

namespace App\Services\Billbee;

use App\Models\Order;
use App\Models\Variant;
use BillbeeDe\BillbeeAPI\Model\Order as BillbeeOrder;
use BillbeeDe\BillbeeAPI\Model\OrderItem as BillbeeOrderItem;
use BillbeeDe\BillbeeAPI\Model\Payment;
use Illuminate\Support\Facades\DB;

/**
 * Copies one Billbee order and its positions into the local tables. Safe to
 * run again for the same order: rows are matched by their Billbee ids.
 */
class SyncBillbeeOrder
{
    /** @var array<string, Variant|null> SKU => variant, filled as orders are synced */
    private array $variantsBySku = [];

    /**
     * Look up all variants with a SKU once, so a long sync does not query per position.
     */
    public function preloadVariants(): void
    {
        $this->variantsBySku = Variant::query()->whereNotNull('sku')->get()->keyBy('sku')->all();
    }

    public function sync(BillbeeOrder $order): SyncedOrder
    {
        return DB::transaction(function () use ($order): SyncedOrder {
            $paymentMethod = $order->paymentMethod?->value;

            if (! empty($order->payments) && $order->payments[0] instanceof Payment) {
                $paymentMethod = $order->payments[0]->sourceTechnology;
            }

            $taxRates = [0, $order->taxRate1, $order->taxRate2];
            $existed = Order::where('billbee_id', $order->id)->exists();

            $orderModel = Order::updateOrCreate(
                ['billbee_id' => $order->id],
                [
                    'status' => $order->state->value,
                    'order_number' => $order->orderNumber,
                    'date' => $order->createdAt,
                    'shipped_at' => $order->shippedAt,
                    'paid_at' => $order->payedAt,
                    'payment_method' => $paymentMethod,
                    'platform' => $order->seller?->platform,
                    'total' => $order->totalCost,
                    'currency' => $order->currency,
                ]
            );

            $touched = [];
            $synced = 0;
            $skipped = 0;

            foreach ($order->orderItems as $item) {
                if (! $item instanceof BillbeeOrderItem || empty($item->billbeeId) || $item->quantity <= 0) {
                    continue;
                }

                $sku = $item->product->sku ?? null;

                if (! $sku) {
                    continue;
                }

                $variant = $this->variantForSku($sku);

                if ($variant === null) {
                    $skipped++;

                    continue;
                }

                $orderModel->positions()->updateOrCreate(
                    ['billbee_id' => $item->billbeeId],
                    [
                        'order_id' => $orderModel->id,
                        'variant_id' => $variant->id,
                        'quantity' => $item->quantity,
                        'price' => round($item->totalPrice / $item->quantity, 2),
                        'tax_percent' => $taxRates[$item->taxIndex] ?? 0,
                    ]
                );

                $touched[$variant->id] = true;
                $synced++;
            }

            return new SyncedOrder(
                created: ! $existed,
                positionsSynced: $synced,
                positionsSkipped: $skipped,
                touchedVariantIds: array_keys($touched),
            );
        });
    }

    private function variantForSku(string $sku): ?Variant
    {
        if (! array_key_exists($sku, $this->variantsBySku)) {
            $this->variantsBySku[$sku] = Variant::where('sku', $sku)->first();
        }

        return $this->variantsBySku[$sku];
    }
}

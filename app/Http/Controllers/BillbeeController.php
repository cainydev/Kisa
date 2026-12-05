<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Variant;
use App\Services\Billbee\BillbeeProductLookup;
use App\Services\Billbee\SyncVariantStock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

use function response;

class BillbeeController extends Controller
{
    public function __construct(
        private BillbeeProductLookup $productLookup,
        private SyncVariantStock $syncStock,
    ) {}

    /**
     * Handle incoming post request and delegate to responsible handler
     */
    public function post(Request $request): Response|JsonResponse
    {
        if ($request->query('Action')) {
            if (! in_array($request->query('Action'), ['SetStock', 'SetOrderState'])) {
                Log::info("[BillbeeController.post]: Invalid action '{$request->query('Action')}'");

                return response('Not implemented', 501);
            }

            return match ($request->query('Action')) {
                'SetStock' => $this->setStock($request),
                'SetOrderState' => $this->setOrderState($request)
            };
        } else {
            return response('Bad Request: missing Action query parameter.', 400);
        }
    }

    /**
     * Billbee reports a product's new available stock.
     */
    private function setStock(Request $request): Response
    {
        $validator = Validator::make($request->all(), [
            'ProductId' => ['required', 'filled'],
            'AvailableStock' => ['required', 'numeric'],
        ]);

        if ($validator->fails()) {
            Log::info('[BillbeeController.setStock]: Rejected bad parameters.', $validator->errors()->toArray());

            return response('Bad Request', 400);
        }

        $productId = (string) $request->input('ProductId');
        $newStock = $request->input('AvailableStock');

        Log::info("[BillbeeController.setStock]: Got setStock request for $productId with new stock: $newStock");

        /** @var Collection<int, Variant> $variants */
        $variants = Variant::where('billbee_id', $productId)->get();

        if ($variants->isEmpty()) {
            try {
                $sku = $this->productLookup->byId($productId)?->sku;
            } catch (Throwable) {
                $sku = null;
            }

            $variants = $sku === null ? collect() : Variant::where('sku', $sku)->get();
        }

        if ($variants->isEmpty()) {
            return response('Product not found', 400);
        }

        if ($variants->count() > 1) {
            return response('Multiple products found', 400);
        }

        $variant = $variants->first();
        $oldStock = $variant->stock;
        $this->syncStock->apply($variant, $newStock);

        Log::info("[BillbeeController.setStock]: Updated stock of {$variant->name} from $oldStock => {$variant->stock}");

        return response('Stock updated');
    }

    /**
     * Handle incoming get requests and delegate to responsible handler
     */
    public function get(Request $request): JsonResponse|Response
    {
        if ($request->query('Action')) {
            if (! in_array($request->query('Action'), ['GetOrders', 'GetProduct'])) {
                Log::info("[BillbeeController.get]: Invalid action '{$request->query('Action')}'");

                return response('Not implemented', 501);
            }

            return match (Str::trim($request->query('Action'))) {
                'GetOrders' => $this->getOrders(),
                'GetProduct' => $this->getProduct($request),
            };
        } else {
            return response('Bad Request: missing Action query parameter.', 400);
        }
    }

    /**
     * Get all orders
     */
    private function getOrders(): JsonResponse
    {
        Log::info('[BillbeeController.getOrders]: Got getOrders request. Returning empty.');

        return response()->json([
            'paging' => [
                'page' => 1,
                'totalCount' => 1,
                'totalPages' => 1,
            ],
            'orders' => [],
        ]);
    }

    /**
     * Get a specific product. Only implemented in order for setStock to work.
     */
    private function getProduct(Request $request): JsonResponse
    {
        if (Validator::make($request->all(), ['ProductId' => ['required', 'filled']])->fails()) {
            Log::info('[BillbeeController.getProduct]: Got getProduct request with bad parameters.', [
                'ProductId' => $request->get('ProductId'),
            ]);

            return response()->json('Bad Request', 400);
        }

        $productId = $request->get('ProductId');
        Log::info("[BillbeeController.getProduct]: Got getProduct request for {$productId}.");

        $variant = Variant::with('product')
            ->where('billbee_id', $productId)
            ->orWhere('sku', $productId)
            ->first();

        if (! $variant) {
            Log::warning("[BillbeeController.getProduct]: Could find variant for {$productId}.");

            return response()->json('Bad Request', 400);
        }

        Log::info("[BillbeeController.getProduct]: Returning product details for {$variant->name}.");

        return response()->json([
            'id' => $variant->billbee_id,
            'title' => $variant->name,
            'quantity' => $variant->stock,
            'sku' => $variant->sku,
        ]);
    }

    /**
     * Update the state of an order
     */
    private function setOrderState(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'OrderId' => ['required', 'filled'],
            'NewStateId' => ['required', 'integer'],
        ]);

        if ($validator->fails()) {
            Log::info('[BillbeeController.setOrderState]: Got setOrderState request with bad parameters.', [
                'OrderId' => $request->get('OrderId'),
                'NewStateId' => $request->get('NewStateId'),
            ]);

            return response()->json('Bad Request', 400);
        }

        Log::info('[BillbeeController.setOrderState]: Got setOrderState request.', [
            'OrderId' => $request->get('OrderId'),
            'NewStateId' => $request->get('NewStateId'),
        ]);

        $order = Order::where('billbee_id', $request->get('OrderId'))->first();

        if ($order === null) {
            Log::info("[BillbeeController.setOrderState]: No order found for Billbee id {$request->get('OrderId')}; acknowledging to stop retries.");

            return response()->json('Order not found', 200);
        }

        $order->status = (int) $request->get('NewStateId');
        $order->save();

        Log::info("[BillbeeController.setOrderState]: Updated order state of order #{$order->order_number} to {$order->status}");

        return response()->json('Order state updated');
    }
}

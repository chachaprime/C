<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Notifications\EcosystemNotification;
use App\Models\WarehouseMovement;
use App\Services\Affiliates\AffiliateCommissionService;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SellerOrderController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $orders = Order::query()
            ->whereHas('items.product', fn ($query) => $query->where('business_id', $business->id))
            ->with(['items' => fn ($query) => $query
                ->whereHas('product', fn ($product) => $product->where('business_id', $business->id))
                ->with(['product:id,name,slug,business_id', 'franchiseBranch:id,branch_name,branch_code', 'fulfillmentWarehouse:id,name,code'])])
            ->latest()
            ->paginate(20);

        $orders->getCollection()->transform(function (Order $order): array {
            return [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'payment_method' => $order->payment_method,
                'currency_code' => $order->currency_code,
                'seller_subtotal' => $order->items->sum(fn ($item) => (float) $item->line_total),
                'created_at' => $order->created_at,
                'items' => $order->items,
            ];
        });

        return response()->json($orders);
    }

    public function batchTraceability(Business $business, Order $order): JsonResponse
    {
        $items = $order->items()
            ->where('business_id', $business->id)
            ->with(['product:id,name,sku', 'variant:id,name,sku', 'fulfillmentWarehouse:id,name,code'])
            ->get();

        abort_if($items->isEmpty(), 404);

        $movements = WarehouseMovement::query()
            ->where('business_id', $business->id)
            ->whereIn('product_id', $items->pluck('product_id')->filter()->unique())
            ->where('reference', 'ORDER-'.$order->order_number)
            ->where('movement_type', 'dispatch')
            ->with(['warehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku'])
            ->orderBy('id')
            ->get()
            ->map(function (WarehouseMovement $movement): array {
                $allocations = [];
                if (preg_match('/Batch allocation: (\\[.*\\])(?: \\| |$)/', (string) $movement->notes, $matches) === 1) {
                    $decoded = json_decode($matches[1], true);
                    $allocations = is_array($decoded) ? $decoded : [];
                }

                return [
                    'movement_id' => $movement->id,
                    'warehouse' => $movement->warehouse,
                    'product' => $movement->product,
                    'variant' => $movement->variant,
                    'quantity_dispatched' => abs((int) $movement->quantity_change),
                    'dispatched_at' => $movement->created_at,
                    'batch_allocations' => $allocations,
                ];
            });

        return response()->json([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'items' => $items,
            'dispatch_movements' => $movements,
        ]);
    }

    public function updateItem(Request $request, Business $business, OrderItem $item, AffiliateCommissionService $affiliateCommissions, LoyaltyService $loyalty): JsonResponse
    {
        abort_unless(
            $item->product()->where('business_id', $business->id)->exists(),
            404
        );

        $data = $request->validate([
            'fulfillment_status' => [
                'required',
                'string',
                Rule::in(['processing', 'ready_to_ship', 'shipped', 'delivered', 'cancelled']),
            ],
        ]);

        $current = $item->fulfillment_status;
        $allowed = [
            'pending' => ['processing'],
            'processing' => ['ready_to_ship'],
            'ready_to_ship' => ['shipped'],
            'shipped' => ['delivered'],
            'delivered' => [],
            'cancelled' => [],
        ];

        if (! in_array($data['fulfillment_status'], $allowed[$current] ?? [], true)) {
            return response()->json([
                'message' => 'This fulfillment status transition is not allowed.',
                'current_status' => $current,
            ], 422);
        }

        $item->update([
            'fulfillment_status' => $data['fulfillment_status'],
            'fulfilled_at' => in_array($data['fulfillment_status'], ['shipped', 'delivered'], true)
                ? now()
                : null,
        ]);

        if ($data['fulfillment_status'] === 'delivered') {
            $affiliateCommissions->recordEligibleForOrder((int) $item->order_id);
            $loyalty->awardForDeliveredOrder(Order::query()->findOrFail($item->order_id));
        }

        $order = Order::query()->select(['id', 'order_number', 'user_id'])->find($item->order_id);
        User::find($order?->user_id)?->notify(new EcosystemNotification(
            'Order item status updated',
            'An item in order '.($order?->order_number ?? $item->order_id).' is now '.$data['fulfillment_status'].'.',
            '/customer/orders',
            'order',
            ['order_id' => $item->order_id, 'order_item_id' => $item->id, 'fulfillment_status' => $data['fulfillment_status']],
        ));

        return response()->json($item->fresh()->load('product:id,name,slug,business_id'));
    }
}

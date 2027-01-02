<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\WarehouseMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminOrderController extends Controller
{
    public function batchTraceability(Order $order): JsonResponse
    {
        $items = $order->items()->with(['product:id,name,sku', 'variant:id,name,sku', 'fulfillmentWarehouse:id,name,code'])->get();
        $productIds = $items->pluck('product_id')->filter()->unique();
        $businessIds = $items->pluck('business_id')->filter()->unique();

        $movements = WarehouseMovement::query()
            ->whereIn('product_id', $productIds)
            ->whereIn('business_id', $businessIds)
            ->where('reference', 'ORDER-'.$order->order_number)
            ->where('movement_type', 'dispatch')
            ->with(['warehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku'])
            ->orderBy('id')
            ->get()
            ->map(function ($movement): array {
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
                    'reference' => $movement->reference,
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

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'string', 'max:40'],
            'payment_status' => ['sometimes', 'string', 'max:40'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $orders = Order::query()
            ->with([
                'user:id,name,email',
                'items.product:id,name,slug,business_id',
                'items.product.business:id,name,slug',
                'items.franchiseBranch:id,branch_name,branch_code',
                'items.fulfillmentWarehouse:id,name,code',
                'deliveryAssignments.rider:id,name,email',
            ])
            ->withCount('items')
            ->when($data['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('order_number', 'like', "%{$term}%")
                        ->orWhereHas('user', function ($customer) use ($term): void {
                            $customer->where('name', 'like', "%{$term}%")
                                ->orWhere('email', 'like', "%{$term}%");
                        });
                });
            })
            ->when($data['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($data['payment_status'] ?? null, fn ($query, string $status) => $query->where('payment_status', $status))
            ->orderByDesc('created_at')
            ->paginate($data['per_page'] ?? 20);

        return response()->json($orders);
    }
}

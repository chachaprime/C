<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminSellerSalesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'payment_status' => ['sometimes', 'string', 'max:40'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $base = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('businesses', 'businesses.id', '=', 'order_items.business_id')
            ->when($filters['payment_status'] ?? null, fn ($query, string $status) => $query->where('orders.payment_status', $status))
            ->when($filters['currency_code'] ?? null, fn ($query, string $currency) => $query->where('orders.currency_code', strtoupper($currency)))
            ->when($filters['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('businesses.name', 'like', "%{$term}%")
                        ->orWhere('orders.order_number', 'like', "%{$term}%")
                        ->orWhere('order_items.product_name', 'like', "%{$term}%");
                });
            });

        $sellerTotals = (clone $base)
            ->select([
                'businesses.id as business_id',
                'businesses.name as business_name',
                'orders.currency_code',
            ])
            ->selectRaw('COUNT(DISTINCT orders.id) as orders_count')
            ->selectRaw('COUNT(order_items.id) as items_count')
            ->selectRaw('COALESCE(SUM(order_items.line_total), 0) as gross_item_sales')
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.payment_status = 'paid' THEN order_items.line_total ELSE 0 END), 0) as paid_item_sales")
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.payment_status = 'unpaid' THEN order_items.line_total ELSE 0 END), 0) as unpaid_item_sales")
            ->groupBy('businesses.id', 'businesses.name', 'orders.currency_code')
            ->orderBy('businesses.name')
            ->get();

        $unattributed = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('order_items.business_id')
            ->when($filters['payment_status'] ?? null, fn ($query, string $status) => $query->where('orders.payment_status', $status))
            ->when($filters['currency_code'] ?? null, fn ($query, string $currency) => $query->where('orders.currency_code', strtoupper($currency)))
            ->when($filters['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('orders.order_number', 'like', "%{$term}%")
                        ->orWhere('order_items.product_name', 'like', "%{$term}%");
                });
            })
            ->select('orders.currency_code')
            ->selectRaw('COUNT(order_items.id) as items_count')
            ->selectRaw('COALESCE(SUM(order_items.line_total), 0) as gross_item_sales')
            ->groupBy('orders.currency_code')
            ->orderBy('orders.currency_code')
            ->get();

        $items = OrderItem::query()
            ->whereHas('order', function ($query) use ($filters): void {
                $query->when($filters['payment_status'] ?? null, fn ($orders, string $status) => $orders->where('payment_status', $status))
                    ->when($filters['currency_code'] ?? null, fn ($orders, string $currency) => $orders->where('currency_code', strtoupper($currency)));
            })
            ->when($filters['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('product_name', 'like', "%{$term}%")
                        ->orWhereHas('order', fn ($order) => $order->where('order_number', 'like', "%{$term}%"))
                        ->orWhereHas('business', fn ($business) => $business->where('name', 'like', "%{$term}%"));
                });
            })
            ->with([
                'order:id,order_number,user_id,status,payment_status,payment_method,currency_code,created_at',
                'order.user:id,name,email',
                'business:id,name,slug',
                'product:id,name,slug,business_id',
            ])
            ->latest('order_items.created_at')
            ->paginate($filters['per_page'] ?? 20);

        return response()->json([
            'seller_totals' => $sellerTotals,
            'unattributed_totals' => $unattributed,
            'items' => $items,
            'notice' => 'Gross seller item sales only. Older order items without a stored seller ID are shown as unattributed; no seller is inferred from current product ownership. Commission, refunds, fees, reserves and payouts are not deducted.',
            'filters' => [
                'search' => $filters['search'] ?? '',
                'payment_status' => $filters['payment_status'] ?? '',
                'currency_code' => strtoupper($filters['currency_code'] ?? ''),
            ],
        ]);
    }
}

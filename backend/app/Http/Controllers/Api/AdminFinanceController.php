<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminFinanceController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $orders = Order::query()
            ->when($filters['from'] ?? null, fn ($query, string $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, string $date) => $query->whereDate('created_at', '<=', $date));

        $byCurrency = (clone $orders)
            ->selectRaw('currency_code, COUNT(*) as orders_count, COALESCE(SUM(grand_total), 0) as order_value')
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN grand_total ELSE 0 END), 0) as paid_value")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'unpaid' THEN grand_total ELSE 0 END), 0) as unpaid_value")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_method = 'cod' AND payment_status = 'unpaid' THEN grand_total ELSE 0 END), 0) as cod_unpaid_value")
            ->groupBy('currency_code')
            ->orderBy('currency_code')
            ->get();

        $paymentStatuses = (clone $orders)
            ->selectRaw('payment_status as name, COUNT(*) as count')
            ->groupBy('payment_status')
            ->orderByDesc('count')
            ->get();

        $paymentMethods = (clone $orders)
            ->selectRaw('payment_method as name, COUNT(*) as count')
            ->groupBy('payment_method')
            ->orderByDesc('count')
            ->get();

        $orderStatuses = (clone $orders)
            ->selectRaw('status as name, COUNT(*) as count')
            ->groupBy('status')
            ->orderByDesc('count')
            ->get();

        $recentOrders = (clone $orders)
            ->with('user:id,name,email')
            ->latest()
            ->limit(10)
            ->get([
                'id', 'order_number', 'user_id', 'status', 'payment_status',
                'payment_method', 'currency_code', 'grand_total', 'created_at',
            ]);

        return response()->json([
            'by_currency' => $byCurrency,
            'payment_statuses' => $paymentStatuses,
            'payment_methods' => $paymentMethods,
            'order_statuses' => $orderStatuses,
            'recent_orders' => $recentOrders,
            'filters' => [
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ],
        ]);
    }
}

<?php

namespace App\Services\Franchise;

use Illuminate\Support\Facades\DB;

final class FranchiseVerifiedSalesService
{
    /**
     * Gross sales eligible for royalties: only franchise-attributed order
     * items which are both delivered and paid. Successful refunds are
     * allocated proportionally across the order's merchandise lines.
     */
    public function summarize(int $branchId, string $currencyCode, string $periodStart, string $periodEnd): array
    {
        $items = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('oi.franchise_branch_id', $branchId)
            ->where('oi.fulfillment_status', 'delivered')
            ->whereNotNull('oi.fulfilled_at')
            ->whereBetween('oi.fulfilled_at', [$periodStart.' 00:00:00', $periodEnd.' 23:59:59'])
            ->where('o.status', 'delivered')
            ->whereIn('o.payment_status', ['paid', 'partially_refunded', 'refunded'])
            ->where('o.currency_code', strtoupper($currencyCode))
            ->orderBy('oi.order_id')
            ->orderBy('oi.id')
            ->get([
                'oi.id', 'oi.order_id', 'oi.line_total',
                'o.subtotal as order_subtotal', 'o.currency_code',
            ]);

        if ($items->isEmpty()) {
            return ['gross_sales_minor' => 0, 'verified_order_count' => 0, 'verified_item_count' => 0, 'items' => []];
        }

        $orderIds = $items->pluck('order_id')->unique()->values();
        $refunds = DB::table('payment_refund_requests')
            ->whereIn('order_id', $orderIds)
            ->where('status', 'succeeded')
            ->select('order_id', DB::raw('SUM(amount_minor) as refunded_minor'))
            ->groupBy('order_id')
            ->pluck('refunded_minor', 'order_id');

        $orderSubtotalMinor = [];
        $orderLineMinor = [];
        foreach ($items as $item) {
            $orderSubtotalMinor[$item->order_id] = (int) round(((float) $item->order_subtotal) * 100);
            $orderLineMinor[$item->id] = (int) round(((float) $item->line_total) * 100);
        }

        $gross = 0;
        $eligibleOrders = [];
        $snapshotItems = [];
        foreach ($items as $item) {
            $lineMinor = $orderLineMinor[$item->id];
            $subtotalMinor = $orderSubtotalMinor[$item->order_id];
            $refundMinor = min((int) ($refunds[$item->order_id] ?? 0), max(0, $subtotalMinor));
            $allocatedRefund = $subtotalMinor > 0
                ? intdiv(($refundMinor * $lineMinor) + intdiv($subtotalMinor, 2), $subtotalMinor)
                : 0;
            $netLine = max(0, $lineMinor - $allocatedRefund);
            $gross += $netLine;
            $snapshotItems[] = [
                'order_id' => (int) $item->order_id,
                'order_item_id' => (int) $item->id,
                'line_gross_minor' => $lineMinor,
                'allocated_refund_minor' => min($lineMinor, $allocatedRefund),
                'net_sales_minor' => $netLine,
            ];
            if ($netLine > 0) {
                $eligibleOrders[$item->order_id] = true;
            }
        }

        return [
            'gross_sales_minor' => $gross,
            'verified_order_count' => count($eligibleOrders),
            'verified_item_count' => $items->count(),
            'items' => $snapshotItems,
        ];
    }
}

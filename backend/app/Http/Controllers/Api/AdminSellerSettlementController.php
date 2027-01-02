<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\OrderItem;
use App\Models\SellerAdjustmentProposal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminSellerSettlementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'business_id' => ['sometimes', 'integer', 'exists:businesses,id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $eligible = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.payment_status', 'paid')
            ->where('order_items.fulfillment_status', 'delivered')
            ->when($filters['business_id'] ?? null, fn ($query, int $id) => $query->where('order_items.business_id', $id))
            ->when($filters['from'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '<=', $date));

        $matched = (clone $eligible)
            ->join('commission_rules', function ($join): void {
                $join->on('commission_rules.business_id', '=', 'order_items.business_id')
                    ->whereRaw('DATE(orders.created_at) >= commission_rules.effective_from')
                    ->where(function ($period): void {
                        $period->whereNull('commission_rules.effective_to')
                            ->orWhereRaw('DATE(orders.created_at) <= commission_rules.effective_to');
                    })
                    ->where(function ($state): void {
                        $state->where('commission_rules.is_active', true)
                            ->orWhereNotNull('commission_rules.effective_to');
                    });
            })
            ->join('businesses', 'businesses.id', '=', 'commission_rules.business_id');

        $totals = (clone $matched)
            ->select([
                'businesses.id as business_id',
                'businesses.name as business_name',
                'orders.currency_code',
            ])
            ->selectRaw('COUNT(order_items.id) as eligible_items')
            ->selectRaw('COALESCE(SUM(order_items.line_total), 0) as eligible_item_sales')
            ->selectRaw('COALESCE(SUM(ROUND(order_items.line_total * commission_rules.commission_rate / 100, 2)), 0) as commission_preview')
            ->selectRaw('COALESCE(SUM(order_items.line_total - ROUND(order_items.line_total * commission_rules.commission_rate / 100, 2)), 0) as estimated_seller_proceeds_before_adjustments')
            ->groupBy('businesses.id', 'businesses.name', 'orders.currency_code')
            ->orderBy('businesses.name')
            ->get();

        $items = (clone $matched)
            ->select([
                'order_items.id',
                'order_items.product_name',
                'order_items.quantity',
                'order_items.line_total',
                'orders.order_number',
                'orders.currency_code',
                'orders.created_at as order_date',
                'businesses.name as business_name',
                'commission_rules.commission_rate',
            ])
            ->selectRaw('ROUND(order_items.line_total * commission_rules.commission_rate / 100, 2) as commission_preview')
            ->orderByDesc('orders.created_at')
            ->orderByDesc('order_items.id')
            ->paginate($filters['per_page'] ?? 25, ['*'], 'page', $filters['page'] ?? 1);

        $unmatchedCount = (clone $eligible)
            ->where(function ($query): void {
                $query->whereNull('order_items.business_id')
                    ->orWhereNotExists(function ($subquery): void {
                        $subquery->select(DB::raw(1))
                            ->from('commission_rules')
                            ->whereColumn('commission_rules.business_id', 'order_items.business_id')
                            ->whereRaw('DATE(orders.created_at) >= commission_rules.effective_from')
                            ->where(function ($period): void {
                                $period->whereNull('commission_rules.effective_to')
                                    ->orWhereRaw('DATE(orders.created_at) <= commission_rules.effective_to');
                            })
                            ->where(function ($state): void {
                                $state->where('commission_rules.is_active', true)
                                    ->orWhereNotNull('commission_rules.effective_to');
                            });
                    });
            })
            ->count('order_items.id');

        $adjustments = SellerAdjustmentProposal::query()
            ->join('businesses', 'businesses.id', '=', 'seller_adjustment_proposals.business_id')
            ->when($filters['business_id'] ?? null, fn ($query, int $id) => $query->where('seller_adjustment_proposals.business_id', $id))
            ->when($filters['from'] ?? null, fn ($query, string $date) => $query->whereDate('seller_adjustment_proposals.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, string $date) => $query->whereDate('seller_adjustment_proposals.created_at', '<=', $date))
            ->select([
                'seller_adjustment_proposals.business_id',
                'businesses.name as business_name',
                'seller_adjustment_proposals.currency_code',
                'seller_adjustment_proposals.status',
            ])
            ->selectRaw('COUNT(seller_adjustment_proposals.id) as proposals_count')
            ->selectRaw("COALESCE(SUM(CASE WHEN seller_adjustment_proposals.direction = 'debit' THEN seller_adjustment_proposals.amount ELSE 0 END), 0) as proposed_debits")
            ->selectRaw("COALESCE(SUM(CASE WHEN seller_adjustment_proposals.direction = 'credit' THEN seller_adjustment_proposals.amount ELSE 0 END), 0) as proposed_credits")
            ->groupBy(
                'seller_adjustment_proposals.business_id',
                'businesses.name',
                'seller_adjustment_proposals.currency_code',
                'seller_adjustment_proposals.status'
            )
            ->orderBy('businesses.name')
            ->orderBy('seller_adjustment_proposals.currency_code')
            ->orderBy('seller_adjustment_proposals.status')
            ->get();

        return response()->json([
            'businesses' => Business::query()
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'business_type']),
            'totals' => $totals,
            'items' => $items->items(),
            'pagination' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
                'from' => $items->firstItem(),
                'to' => $items->lastItem(),
            ],
            'unmatched_items_count' => $unmatchedCount,
            'adjustment_summaries' => $adjustments,
            'filters' => [
                'business_id' => $filters['business_id'] ?? null,
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ],
            'notice' => 'Read-only settlement preview. It includes paid orders with delivered seller items and matching effective commission rules. Approved adjustment proposals are shown separately and are not deducted or credited because no accounting ledger or payout posting exists. Unmatched items are excluded from seller proceeds estimates.',
        ]);
    }

    public function export(Request $request)
    {
        $filters = $request->validate([
            'business_id' => ['sometimes', 'integer', 'exists:businesses,id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $query = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('commission_rules', function ($join): void {
                $join->on('commission_rules.business_id', '=', 'order_items.business_id')
                    ->whereRaw('DATE(orders.created_at) >= commission_rules.effective_from')
                    ->where(function ($period): void {
                        $period->whereNull('commission_rules.effective_to')
                            ->orWhereRaw('DATE(orders.created_at) <= commission_rules.effective_to');
                    })
                    ->where(function ($state): void {
                        $state->where('commission_rules.is_active', true)
                            ->orWhereNotNull('commission_rules.effective_to');
                    });
            })
            ->join('businesses', 'businesses.id', '=', 'commission_rules.business_id')
            ->where('orders.payment_status', 'paid')
            ->where('order_items.fulfillment_status', 'delivered')
            ->when($filters['business_id'] ?? null, fn ($builder, int $id) => $builder->where('order_items.business_id', $id))
            ->when($filters['from'] ?? null, fn ($builder, string $date) => $builder->whereDate('orders.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($builder, string $date) => $builder->whereDate('orders.created_at', '<=', $date))
            ->select([
                'orders.order_number',
                'orders.currency_code',
                'orders.created_at as order_date',
                'businesses.name as seller_name',
                'order_items.product_name',
                'order_items.quantity',
                'order_items.line_total',
                'commission_rules.commission_rate',
            ])
            ->selectRaw('ROUND(order_items.line_total * commission_rules.commission_rate / 100, 2) as commission_preview')
            ->orderBy('orders.created_at')
            ->orderBy('order_items.id');

        $filename = 'chacha-settlement-preview-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['NOTICE', 'Read-only settlement preview; not a payout instruction. No adjustments are posted.']);
            fputcsv($output, ['Order number', 'Order date', 'Seller', 'Product', 'Quantity', 'Currency', 'Item sales', 'Commission rate (%)', 'Commission estimate', 'Seller proceeds before adjustments']);
            $query->chunk(500, function ($rows) use ($output): void {
                foreach ($rows as $row) {
                    $sales = (float) $row->line_total;
                    $commission = (float) $row->commission_preview;
                    fputcsv($output, [
                        $row->order_number,
                        $row->order_date,
                        $row->seller_name,
                        $row->product_name,
                        $row->quantity,
                        $row->currency_code,
                        number_format($sales, 2, '.', ''),
                        number_format((float) $row->commission_rate, 2, '.', ''),
                        number_format($commission, 2, '.', ''),
                        number_format($sales - $commission, 2, '.', ''),
                    ]);
                }
            });
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

}

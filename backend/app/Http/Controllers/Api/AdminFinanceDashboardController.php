<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminFinanceDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        $orders = DB::table('orders')
            ->when($from, fn ($query) => $query->whereDate('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('created_at', '<=', $to));

        $orderTotals = (clone $orders)
            ->select('currency_code')
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('COALESCE(SUM(grand_total), 0) as gross_order_value')
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN grand_total ELSE 0 END), 0) as paid_order_value")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status != 'paid' THEN grand_total ELSE 0 END), 0) as unpaid_order_value")
            ->groupBy('currency_code')
            ->orderBy('currency_code')
            ->get();

        $ledger = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->where('journals.status', 'posted')
            ->when($from, fn ($query) => $query->whereDate('journals.effective_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('journals.effective_at', '<=', $to));

        $ledgerTotals = (clone $ledger)
            ->select('postings.currency_code')
            ->selectRaw("COALESCE(SUM(CASE WHEN postings.account_code = 'marketplace_commission_revenue' AND postings.direction = 'credit' THEN postings.amount_minor ELSE 0 END), 0) as commission_revenue_minor")
            ->selectRaw("COALESCE(SUM(CASE WHEN postings.account_code = 'seller_wallet_payable' AND postings.direction = 'credit' THEN postings.amount_minor WHEN postings.account_code = 'seller_wallet_payable' AND postings.direction = 'debit' THEN -postings.amount_minor ELSE 0 END), 0) as seller_wallet_payable_net_minor")
            ->selectRaw("COALESCE(SUM(CASE WHEN postings.account_code = 'payment_gateway_clearing' AND postings.direction = 'credit' THEN postings.amount_minor WHEN postings.account_code = 'payment_gateway_clearing' AND postings.direction = 'debit' THEN -postings.amount_minor ELSE 0 END), 0) as gateway_clearing_net_minor")
            ->groupBy('postings.currency_code')
            ->orderBy('postings.currency_code')
            ->get();

        $walletBalances = DB::table('seller_wallet_entries')
            ->select('currency_code')
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount_minor WHEN direction = 'debit' THEN -amount_minor ELSE 0 END), 0) as seller_wallet_balance_minor")
            ->when($from, fn ($query) => $query->whereDate('posted_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('posted_at', '<=', $to))
            ->groupBy('currency_code')
            ->orderBy('currency_code')
            ->get();

        $payouts = DB::table('seller_payout_requests')
            ->select('currency_code', 'status')
            ->selectRaw('COUNT(*) as requests_count')
            ->selectRaw('COALESCE(SUM(amount_minor), 0) as amount_minor')
            ->when($from, fn ($query) => $query->whereDate('requested_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('requested_at', '<=', $to))
            ->groupBy('currency_code', 'status')
            ->orderBy('currency_code')
            ->orderBy('status')
            ->get();

        $dailyLedger = (clone $ledger)
            ->selectRaw('DATE(journals.effective_at) as date')
            ->addSelect('postings.currency_code')
            ->selectRaw("COALESCE(SUM(CASE WHEN postings.account_code = 'marketplace_commission_revenue' AND postings.direction = 'credit' THEN postings.amount_minor ELSE 0 END), 0) as commission_revenue_minor")
            ->selectRaw("COALESCE(SUM(CASE WHEN postings.account_code = 'seller_wallet_payable' AND postings.direction = 'credit' THEN postings.amount_minor WHEN postings.account_code = 'seller_wallet_payable' AND postings.direction = 'debit' THEN -postings.amount_minor ELSE 0 END), 0) as seller_wallet_payable_net_minor")
            ->groupByRaw('DATE(journals.effective_at), postings.currency_code')
            ->orderBy('date')
            ->orderBy('postings.currency_code')
            ->limit(180)
            ->get();

        return response()->json([
            'orders_by_currency' => $orderTotals,
            'ledger_by_currency' => $ledgerTotals,
            'wallet_balances_by_currency' => $walletBalances,
            'payouts_by_currency_and_status' => $payouts,
            'daily_ledger_trend' => $dailyLedger,
            'filters' => ['from' => $from, 'to' => $to],
            'definitions' => [
                'amounts' => 'Order values use the orders table decimal amounts. Ledger and wallet amounts are integer minor units (for example, cents/paisa).',
                'wallet_balances' => 'Net of wallet entries within the selected date range, not a lifetime balance when a from date is supplied.',
                'commission_revenue' => 'Posted ledger credits to marketplace_commission_revenue only; no estimates are included.',
                'payouts' => 'Payout requests are grouped by their current status and request date; amounts are not summed across currencies.',
                'trend' => 'Daily posted ledger totals, grouped by currency. No cross-currency conversion is performed.',
            ],
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminReceivablesPayablesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $currency = isset($filters['currency_code']) ? strtoupper($filters['currency_code']) : null;
        $today = now()->toDateString();

        $orders = DB::table('orders as orders')
            ->join('users', 'users.id', '=', 'orders.user_id')
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'refunded'])
            ->whereIn('orders.payment_status', ['unpaid', 'pending', 'requires_action', 'processing', 'failed'])
            ->when($currency, fn ($q) => $q->where('orders.currency_code', $currency))
            ->select([
                'orders.id', 'orders.order_number', 'orders.status', 'orders.payment_status',
                'orders.payment_method', 'orders.currency_code', 'orders.grand_total',
                'orders.created_at', 'users.name as customer_name', 'users.email as customer_email',
            ])
            ->orderBy('orders.created_at')
            ->paginate($filters['per_page'] ?? 25, ['*'], 'orders_page');

        $orderRows = $orders->getCollection()->map(function ($row): array {
            $amount = (string) $row->grand_total;
            [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
            $minor = ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
            $days = max(0, now()->startOfDay()->diffInDays(\Carbon\CarbonImmutable::parse($row->created_at)->startOfDay(), false) * -1);
            return [
                'id' => (int) $row->id,
                'order_number' => $row->order_number,
                'customer_name' => $row->customer_name,
                'customer_email' => $row->customer_email,
                'order_status' => $row->status,
                'payment_status' => $row->payment_status,
                'payment_method' => $row->payment_method,
                'currency_code' => $row->currency_code,
                'amount_minor' => $minor,
                'created_at' => $row->created_at,
                'age_days' => $days,
                'age_bucket' => $days <= 30 ? '0_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : 'over_90')),
            ];
        })->values();

        $orderBase = DB::table('orders')
            ->whereNotIn('status', ['cancelled', 'canceled', 'refunded'])
            ->whereIn('payment_status', ['unpaid', 'pending', 'requires_action', 'processing', 'failed'])
            ->when($currency, fn ($q) => $q->where('currency_code', $currency));
        $amountToMinor = function ($amount): int {
            $amount = (string) $amount;
            [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
            return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
        };
        $orderTotals = (clone $orderBase)->select('currency_code')
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('SUM(grand_total) as outstanding_amount')
            ->groupBy('currency_code')->get()->keyBy('currency_code');
        $ageingTotals = (clone $orderBase)
            ->select('currency_code')
            ->selectRaw("CASE WHEN created_at >= ? THEN '0_30' WHEN created_at >= ? THEN '31_60' WHEN created_at >= ? THEN '61_90' ELSE 'over_90' END as age_bucket", [
                now()->subDays(30)->toDateTimeString(),
                now()->subDays(60)->toDateTimeString(),
                now()->subDays(90)->toDateTimeString(),
            ])
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('SUM(grand_total) as outstanding_amount')
            ->groupBy('currency_code', 'age_bucket')->get();
        $ordersSummary = $orderTotals->map(function ($total, $code) use ($ageingTotals, $amountToMinor): array {
            $ageing = $ageingTotals->where('currency_code', $code)->mapWithKeys(fn ($row) => [
                $row->age_bucket => [
                    'count' => (int) $row->orders_count,
                    'amount_minor' => $amountToMinor($row->outstanding_amount),
                ],
            ]);
            return [
                'currency_code' => $code,
                'orders_count' => (int) $total->orders_count,
                'outstanding_minor' => $amountToMinor($total->outstanding_amount),
                'ageing' => $ageing,
            ];
        })->values();

        $expenses = DB::table('operating_expenses')
            ->where('status', 'approved')
            ->when($currency, fn ($q) => $q->where('currency_code', $currency))
            ->orderBy('expense_date')
            ->orderBy('id')
            ->get(['id', 'category', 'description', 'vendor_name', 'reference', 'amount_minor', 'currency_code', 'expense_date']);

        $expenseRows = $expenses->map(function ($row) use ($today): array {
            $days = max(0, \Carbon\CarbonImmutable::parse($row->expense_date)->startOfDay()->diffInDays(\Carbon\CarbonImmutable::parse($today)->startOfDay()));
            return [
                'id' => (int) $row->id,
                'category' => $row->category,
                'description' => $row->description,
                'vendor_name' => $row->vendor_name,
                'reference' => $row->reference,
                'amount_minor' => (int) $row->amount_minor,
                'currency_code' => $row->currency_code,
                'expense_date' => $row->expense_date,
                'age_days' => $days,
                'age_bucket' => $days <= 30 ? '0_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : 'over_90')),
            ];
        })->values();

        $expensesSummary = $expenseRows->groupBy('currency_code')->map(fn ($items, $code) => [
            'currency_code' => $code,
            'bills_count' => $items->count(),
            'approved_unpaid_minor' => (int) $items->sum('amount_minor'),
            'ageing' => $items->groupBy('age_bucket')->map(fn ($bucket) => [
                'count' => $bucket->count(),
                'amount_minor' => (int) $bucket->sum('amount_minor'),
            ]),
        ])->values();

        $entryTotals = DB::table('seller_wallet_entries')
            ->select('wallet_account_id')
            ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE 0 END) as credits_minor")
            ->selectRaw("SUM(CASE WHEN direction = 'debit' THEN amount_minor ELSE 0 END) as debits_minor")
            ->groupBy('wallet_account_id');

        $payoutTotals = DB::table('seller_payout_requests')
            ->whereIn('status', ['requested', 'approved', 'processing'])
            ->select('wallet_account_id')
            ->selectRaw('SUM(amount_minor) as reserved_payouts_minor')
            ->groupBy('wallet_account_id');

        $wallets = DB::table('seller_wallet_accounts as wallets')
            ->join('businesses', 'businesses.id', '=', 'wallets.business_id')
            ->leftJoinSub($entryTotals, 'entry_totals', fn ($join) => $join->on('entry_totals.wallet_account_id', '=', 'wallets.id'))
            ->leftJoinSub($payoutTotals, 'payout_totals', fn ($join) => $join->on('payout_totals.wallet_account_id', '=', 'wallets.id'))
            ->where('wallets.status', 'active')
            ->when($currency, fn ($q) => $q->where('wallets.currency_code', $currency))
            ->select([
                'wallets.id', 'wallets.business_id', 'wallets.currency_code',
                'businesses.name as business_name',
            ])
            ->selectRaw('COALESCE(entry_totals.credits_minor, 0) as credits_minor')
            ->selectRaw('COALESCE(entry_totals.debits_minor, 0) as debits_minor')
            ->selectRaw('COALESCE(payout_totals.reserved_payouts_minor, 0) as reserved_payouts_minor')
            ->orderBy('wallets.currency_code')->orderBy('businesses.name')
            ->get()
            ->map(function ($row): array {
                $credits = (int) $row->credits_minor;
                $debits = (int) $row->debits_minor;
                $reserved = (int) $row->reserved_payouts_minor;
                return [
                    'business_id' => (int) $row->business_id,
                    'business_name' => $row->business_name,
                    'currency_code' => $row->currency_code,
                    'wallet_credits_minor' => $credits,
                    'wallet_debits_minor' => $debits,
                    'reserved_payouts_minor' => $reserved,
                    'seller_payable_minor' => $credits - $debits,
                    'available_to_request_minor' => $credits - $debits - $reserved,
                ];
            });

        $walletSummary = $wallets->groupBy('currency_code')->map(fn ($items, $code) => [
            'currency_code' => $code,
            'seller_accounts' => $items->count(),
            'seller_payable_minor' => (int) $items->sum('seller_payable_minor'),
            'reserved_payouts_minor' => (int) $items->sum('reserved_payouts_minor'),
            'available_to_request_minor' => (int) $items->sum('available_to_request_minor'),
        ])->values();

        return response()->json([
            'as_of' => $today,
            'customer_unpaid_orders' => [
                'data' => $orderRows,
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'total' => $orders->total(),
                'summary_by_currency' => $ordersSummary,
            ],
            'approved_unpaid_expenses' => [
                'data' => $expenseRows,
                'summary_by_currency' => $expensesSummary,
            ],
            'seller_wallet_payables' => [
                'data' => $wallets->values(),
                'summary_by_currency' => $walletSummary,
            ],
            'notice' => 'Read-only operational exposure report. Unpaid and pending order values are operational exposure, not recognized accounts receivable; failed payment attempts do not prove customer debt or delivery acceptance. Approved expenses are operating-expense payables, not a complete supplier invoice register. Seller wallet payable is the net posted wallet balance; reserved payouts reduce available-to-request amounts but do not reduce the payable until a verified payout succeeds. Amounts are separated by currency.',
        ]);
    }
}

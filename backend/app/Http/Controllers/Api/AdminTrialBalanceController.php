<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminTrialBalanceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'as_of' => ['sometimes', 'date'],
        ]);
        $asOf = $filters['as_of'] ?? now()->toDateString();

        $rows = DB::table('payment_ledger_accounts as accounts')
            ->join('payment_ledger_postings as postings', 'postings.account_code', '=', 'accounts.account_code')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->where('journals.status', 'posted')
            ->whereDate('journals.effective_at', '<=', $asOf)
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->select([
                'accounts.account_code', 'accounts.account_name', 'accounts.account_type',
                'accounts.normal_balance', 'postings.currency_code',
            ])
            ->selectRaw("SUM(CASE WHEN postings.direction = 'debit' THEN postings.amount_minor ELSE 0 END) as debit_total_minor")
            ->selectRaw("SUM(CASE WHEN postings.direction = 'credit' THEN postings.amount_minor ELSE 0 END) as credit_total_minor")
            ->groupBy('accounts.account_code', 'accounts.account_name', 'accounts.account_type', 'accounts.normal_balance', 'postings.currency_code')
            ->orderBy('postings.currency_code')->orderBy('accounts.account_code')->get();

        $unmapped = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->leftJoin('payment_ledger_accounts as accounts', 'accounts.account_code', '=', 'postings.account_code')
            ->where('journals.status', 'posted')
            ->whereNull('accounts.id')
            ->whereDate('journals.effective_at', '<=', $asOf)
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->select('postings.account_code', 'postings.currency_code')
            ->selectRaw('COUNT(postings.id) as posting_count')
            ->selectRaw("SUM(CASE WHEN postings.direction = 'debit' THEN postings.amount_minor ELSE 0 END) as debit_total_minor")
            ->selectRaw("SUM(CASE WHEN postings.direction = 'credit' THEN postings.amount_minor ELSE 0 END) as credit_total_minor")
            ->groupBy('postings.account_code', 'postings.currency_code')
            ->get();

        $mismatchesByJournalCurrency = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->where('journals.status', 'posted')
            ->whereColumn('postings.currency_code', '<>', 'journals.currency_code')
            ->whereDate('journals.effective_at', '<=', $asOf)
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where(function ($currencyQuery) use ($v): void {
                $currencyQuery->where('postings.currency_code', strtoupper($v))
                    ->orWhere('journals.currency_code', strtoupper($v));
            }))
            ->select('journals.currency_code as currency_code')
            ->selectRaw('COUNT(DISTINCT postings.id) as mismatch_count')
            ->groupBy('journals.currency_code');

        $mismatchesByPostingCurrency = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->where('journals.status', 'posted')
            ->whereColumn('postings.currency_code', '<>', 'journals.currency_code')
            ->whereDate('journals.effective_at', '<=', $asOf)
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where(function ($currencyQuery) use ($v): void {
                $currencyQuery->where('postings.currency_code', strtoupper($v))
                    ->orWhere('journals.currency_code', strtoupper($v));
            }))
            ->select('postings.currency_code as currency_code')
            ->selectRaw('COUNT(DISTINCT postings.id) as mismatch_count')
            ->groupBy('postings.currency_code');

        $currencyMismatches = $mismatchesByJournalCurrency
            ->unionAll($mismatchesByPostingCurrency)
            ->get()
            ->groupBy('currency_code')
            ->map(fn ($items): int => (int) $items->sum('mismatch_count'))
            ->sortKeys();

        $trialRows = $rows->map(function ($row): array {
            $debit = (int) $row->debit_total_minor;
            $credit = (int) $row->credit_total_minor;
            $net = $row->normal_balance === 'debit' ? $debit - $credit : $credit - $debit;
            return [
                'account_code' => $row->account_code,
                'account_name' => $row->account_name,
                'account_type' => $row->account_type,
                'normal_balance' => $row->normal_balance,
                'currency_code' => $row->currency_code,
                'debit_total_minor' => $debit,
                'credit_total_minor' => $credit,
                'net_balance_minor' => $net,
                'trial_debit_minor' => max(0, $row->normal_balance === 'debit' ? $net : -$net),
                'trial_credit_minor' => max(0, $row->normal_balance === 'credit' ? $net : -$net),
            ];
        });

        $currencies = $trialRows->pluck('currency_code')
            ->merge($unmapped->pluck('currency_code'))
            ->merge($currencyMismatches->keys())
            ->unique()
            ->sort()
            ->values();

        $trialTotals = $currencies->map(function ($currency) use ($trialRows, $unmapped, $currencyMismatches): array {
            $items = $trialRows->where('currency_code', $currency);
            $debits = (int) $items->sum('trial_debit_minor');
            $credits = (int) $items->sum('trial_credit_minor');
            $unmappedCount = (int) $unmapped->where('currency_code', $currency)->sum('posting_count');
            $currencyMismatchCount = (int) $currencyMismatches->get($currency, 0);
            return [
                'currency_code' => $currency,
                'debit_minor' => $debits,
                'credit_minor' => $credits,
                'difference_minor' => $debits - $credits,
                'unmapped_posting_count' => $unmappedCount,
                'currency_mismatch_posting_count' => $currencyMismatchCount,
                'balanced' => $debits === $credits && $unmappedCount === 0 && $currencyMismatchCount === 0,
            ];
        });

        $balanceSheet = $currencies->map(function ($currency) use ($trialRows, $asOf, $unmapped, $currencyMismatches): array {
            $items = $trialRows->where('currency_code', $currency);
            $assets = (int) $items->where('account_type', 'asset')->sum('net_balance_minor');
            $liabilities = (int) $items->where('account_type', 'liability')->sum('net_balance_minor');
            $equityAccounts = (int) $items->where('account_type', 'equity')->sum('net_balance_minor');
            $revenue = (int) $items->where('account_type', 'revenue')->sum('net_balance_minor');
            $expenses = (int) $items->where('account_type', 'expense')->sum('net_balance_minor');
            $currentEarnings = $revenue - $expenses;
            $equity = $equityAccounts + $currentEarnings;

            return [
                'currency_code' => $currency,
                'as_of' => $asOf,
                'assets_minor' => $assets,
                'liabilities_minor' => $liabilities,
                'equity_accounts_minor' => $equityAccounts,
                'current_earnings_minor' => $currentEarnings,
                'total_equity_minor' => $equity,
                'liabilities_and_equity_minor' => $liabilities + $equity,
                'balance_difference_minor' => $assets - $liabilities - $equity,
                'unmapped_posting_count' => (int) $unmapped->where('currency_code', $currency)->sum('posting_count'),
                'currency_mismatch_posting_count' => (int) $currencyMismatches->get($currency, 0),
                'balanced' => $assets === $liabilities + $equity
                    && (int) $unmapped->where('currency_code', $currency)->sum('posting_count') === 0
                    && (int) $currencyMismatches->get($currency, 0) === 0,
                'asset_accounts' => $items->where('account_type', 'asset')->values(),
                'liability_accounts' => $items->where('account_type', 'liability')->values(),
                'equity_accounts' => $items->where('account_type', 'equity')->values(),
            ];
        })->values();

        return response()->json([
            'as_of' => $asOf,
            'trial_balance' => [
                'rows' => $trialRows->values(),
                'totals_by_currency' => $trialTotals,
            ],
            'balance_sheet' => $balanceSheet,
            'unmapped_postings' => $unmapped,
            'currency_mismatches' => $currencyMismatches->map(fn ($count, $currency): array => [
                'currency_code' => $currency,
                'posting_count' => $count,
            ])->values(),
            'notice' => 'Read-only reports from posted journal lines only, calculated independently by currency and effective date. Current earnings are posted revenue less posted expenses; this is a management balance sheet, not statutory accounts. Unmapped posting account codes are excluded from account totals and explicitly reported. Journal/posting currency mismatches are also reported and prevent a balanced status.  Missing opening balances, inventory valuation, tax, depreciation, accruals and unrecorded assets or liabilities can cause a balance difference. Do not treat a balanced trial balance as proof of bank reconciliation.',
        ]);
    }
}

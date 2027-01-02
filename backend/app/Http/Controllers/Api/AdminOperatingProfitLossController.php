<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminOperatingProfitLossController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $revenue = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->where('journals.status', 'posted')
            ->where('postings.account_code', 'marketplace_commission_revenue')
            ->where('postings.direction', 'credit')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->select('postings.currency_code')
            ->selectRaw('SUM(postings.amount_minor) as commission_revenue_minor')
            ->groupBy('postings.currency_code')->get()->keyBy('currency_code');

        $expensePostings = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->where('journals.status', 'posted')
            ->where('journals.source_type', 'operating_expense_approval')
            ->where('postings.direction', 'debit')
            ->whereIn('postings.account_code', [
                'operating_expense_payment_gateway_fee',
                'operating_expense_bank_charge',
                'operating_expense_logistics',
                'operating_expense_salary',
                'operating_expense_office_rent',
                'operating_expense_marketing',
                'operating_expense_software',
                'operating_expense_other',
            ])
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->select('postings.account_code', 'postings.currency_code')
            ->selectRaw('SUM(postings.amount_minor) as recognised_expense_minor')
            ->groupBy('postings.account_code', 'postings.currency_code')->get();

        $expenseStatus = DB::table('operating_expenses')
            ->whereIn('status', ['approved', 'paid'])
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('expense_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('expense_date', '<=', $v))
            ->select('currency_code')
            ->selectRaw("SUM(CASE WHEN status = 'paid' THEN amount_minor ELSE 0 END) as paid_expense_minor")
            ->selectRaw("SUM(CASE WHEN status = 'approved' THEN amount_minor ELSE 0 END) as approved_unpaid_expense_minor")
            ->groupBy('currency_code')->get()->keyBy('currency_code');

        $currencies = collect($revenue->keys())
            ->merge($expensePostings->pluck('currency_code'))
            ->merge($expenseStatus->keys())->unique()->sort()->values();

        $statements = $currencies->map(function (string $currency) use ($revenue, $expensePostings, $expenseStatus): array {
            $revenueMinor = (int) ($revenue->get($currency)->commission_revenue_minor ?? 0);
            $rows = $expensePostings->where('currency_code', $currency);
            $expenseMinor = (int) $rows->sum('recognised_expense_minor');
            $status = $expenseStatus->get($currency);

            return [
                'currency_code' => $currency,
                'posted_commission_revenue_minor' => $revenueMinor,
                'posted_operating_expense_minor' => $expenseMinor,
                'paid_expense_evidence_minor' => (int) ($status->paid_expense_minor ?? 0),
                'approved_unpaid_expense_minor' => (int) ($status->approved_unpaid_expense_minor ?? 0),
                'management_contribution_minor' => $revenueMinor - $expenseMinor,
                'expense_breakdown' => $rows->map(fn ($row): array => [
                    'category' => str_replace('operating_expense_', '', $row->account_code),
                    'recognised_expense_minor' => (int) $row->recognised_expense_minor,
                ])->values(),
            ];
        })->values();

        return response()->json([
            'statements' => $statements,
            'basis' => [
                'revenue' => 'Posted credits to marketplace_commission_revenue only.',
                'expenses' => 'Posted debit journal lines from approved operating expense records only. Payment evidence status is shown separately.',
                'limitations' => 'Management contribution is not statutory net profit. Payment evidence is not independently verified and does not clear operating_expenses_payable. Taxes, cost of goods, payroll accruals, depreciation and other accounts may be absent. Provider settlement fees must not be duplicated.',
            ],
        ]);
    }
}

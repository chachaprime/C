<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentLedgerAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminGeneralLedgerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'account_code' => ['sometimes', 'string', 'max:64'],
            'source_type' => ['sometimes', 'string', 'max:64'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $postingQuery = DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals', 'journals.id', '=', 'postings.journal_id')
            ->where('journals.status', 'posted')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('postings.currency_code', strtoupper($v)))
            ->when($filters['account_code'] ?? null, fn ($q, $v) => $q->where('postings.account_code', $v))
            ->when($filters['source_type'] ?? null, fn ($q, $v) => $q->where('journals.source_type', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v));

        $balances = (clone $postingQuery)
            ->select([
                'postings.account_code',
                'postings.currency_code',
            ])
            ->selectRaw("SUM(CASE WHEN postings.direction = 'debit' THEN postings.amount_minor ELSE 0 END) as debit_total_minor")
            ->selectRaw("SUM(CASE WHEN postings.direction = 'credit' THEN postings.amount_minor ELSE 0 END) as credit_total_minor")
            ->groupBy('postings.account_code', 'postings.currency_code')
            ->get()
            ->keyBy(fn ($row) => $row->account_code.'|'.$row->currency_code);

        $accounts = PaymentLedgerAccount::query()->where('is_active', true)
            ->when($filters['account_code'] ?? null, fn ($q, $v) => $q->where('account_code', $v))
            ->orderBy('account_code')->get();

        $accountBalances = $accounts->flatMap(function (PaymentLedgerAccount $account) use ($balances) {
            $currencies = $balances->filter(fn ($row) => $row->account_code === $account->account_code);
            return $currencies->map(function ($row) use ($account): array {
                $debit = (int) $row->debit_total_minor;
                $credit = (int) $row->credit_total_minor;
                return [
                    'account_code' => $account->account_code,
                    'account_name' => $account->account_name,
                    'account_type' => $account->account_type,
                    'normal_balance' => $account->normal_balance,
                    'currency_code' => $row->currency_code,
                    'debit_total_minor' => $debit,
                    'credit_total_minor' => $credit,
                    'net_balance_minor' => $account->normal_balance === 'debit' ? $debit - $credit : $credit - $debit,
                ];
            });
        })->values();

        $journals = DB::table('payment_ledger_journals as journals')
            ->leftJoin('payment_ledger_postings as postings', 'postings.journal_id', '=', 'journals.id')
            ->when($filters['account_code'] ?? null, fn ($q, $v) => $q->whereExists(fn ($sub) => $sub
                ->selectRaw('1')
                ->from('payment_ledger_postings as account_filter_postings')
                ->whereColumn('account_filter_postings.journal_id', 'journals.id')
                ->where('account_filter_postings.account_code', $v)))
            ->select([
                'journals.id', 'journals.journal_number', 'journals.source_type', 'journals.source_id',
                'journals.order_id', 'journals.payment_attempt_id', 'journals.provider_code',
                'journals.provider_reference', 'journals.currency_code', 'journals.effective_at',
                'journals.recorded_at', 'journals.status',
            ])
            ->selectRaw("COALESCE(SUM(CASE WHEN postings.direction = 'debit' THEN postings.amount_minor ELSE 0 END), 0) as debit_total_minor")
            ->selectRaw("COALESCE(SUM(CASE WHEN postings.direction = 'credit' THEN postings.amount_minor ELSE 0 END), 0) as credit_total_minor")
            ->selectRaw('COUNT(postings.id) as posting_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN postings.currency_code <> journals.currency_code THEN 1 ELSE 0 END), 0) as currency_mismatch_count')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('journals.currency_code', strtoupper($v)))
            ->when($filters['source_type'] ?? null, fn ($q, $v) => $q->where('journals.source_type', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->groupBy([
                'journals.id', 'journals.journal_number', 'journals.source_type', 'journals.source_id',
                'journals.order_id', 'journals.payment_attempt_id', 'journals.provider_code',
                'journals.provider_reference', 'journals.currency_code', 'journals.effective_at',
                'journals.recorded_at', 'journals.status',
            ])
            ->orderByDesc('journals.effective_at')
            ->paginate($filters['per_page'] ?? 25);

        $journalRows = $journals->getCollection()->map(function ($journal): array {
            $debit = (int) $journal->debit_total_minor;
            $credit = (int) $journal->credit_total_minor;
            return [
                'id' => $journal->id,
                'journal_number' => $journal->journal_number,
                'source_type' => $journal->source_type,
                'source_id' => $journal->source_id,
                'order_id' => $journal->order_id,
                'payment_attempt_id' => $journal->payment_attempt_id,
                'provider_code' => $journal->provider_code,
                'provider_reference' => $journal->provider_reference,
                'currency_code' => $journal->currency_code,
                'effective_at' => $journal->effective_at,
                'recorded_at' => $journal->recorded_at,
                'status' => $journal->status,
                'debit_total_minor' => $debit,
                'credit_total_minor' => $credit,
                'posting_count' => (int) $journal->posting_count,
                'currency_mismatch_count' => (int) $journal->currency_mismatch_count,
                'balanced' => $debit === $credit && $debit > 0 && (int) $journal->currency_mismatch_count === 0,
            ];
        });

        $totals = DB::table('payment_ledger_journals as journals')
            ->join('payment_ledger_postings as postings', 'postings.journal_id', '=', 'journals.id')
            ->where('journals.status', 'posted')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('journals.currency_code', strtoupper($v)))
            ->when($filters['account_code'] ?? null, fn ($q, $v) => $q->where('postings.account_code', $v))
            ->when($filters['source_type'] ?? null, fn ($q, $v) => $q->where('journals.source_type', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('journals.effective_at', '<=', $v))
            ->select('journals.currency_code')
            ->selectRaw("SUM(CASE WHEN postings.direction = 'debit' THEN postings.amount_minor ELSE 0 END) as debit_total_minor")
            ->selectRaw("SUM(CASE WHEN postings.direction = 'credit' THEN postings.amount_minor ELSE 0 END) as credit_total_minor")
            ->groupBy('journals.currency_code')->get();

        return response()->json([
            'accounts' => $accounts->map(fn ($account) => [
                'account_code' => $account->account_code,
                'account_name' => $account->account_name,
                'account_type' => $account->account_type,
                'normal_balance' => $account->normal_balance,
                'description' => $account->description,
                'is_system' => $account->is_system,
            ]),
            'balances' => $accountBalances,
            'totals_by_currency' => $totals,
            'journals' => [
                'data' => $journalRows->values(),
                'current_page' => $journals->currentPage(),
                'last_page' => $journals->lastPage(),
                'per_page' => $journals->perPage(),
                'total' => $journals->total(),
            ],
            'notice' => 'Read-only general ledger view. Balances are calculated from posted journal lines only and are separated by currency. This report does not create, edit or reverse accounting entries.',
        ]);
    }
}

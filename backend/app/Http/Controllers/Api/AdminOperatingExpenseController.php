<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OperatingExpense;
use App\Models\OperatingExpenseEvent;
use App\Services\Payments\OperatingExpenseLedgerPostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminOperatingExpenseController extends Controller
{
    private const CATEGORIES = ['payment_gateway_fee', 'bank_charge', 'logistics', 'salary', 'office_rent', 'marketing', 'software', 'other'];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['pending_review', 'approved', 'rejected', 'paid'])],
            'category' => ['sometimes', Rule::in(self::CATEGORIES)],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $expenses = OperatingExpense::query()
            ->with(['creator:id,name', 'reviewer:id,name', 'events.actor:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('expense_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('expense_date', '<=', $v))
            ->latest('expense_date')->latest('id')->paginate($filters['per_page'] ?? 25);

        $totals = OperatingExpense::query()->whereIn('status', ['approved', 'paid'])
            ->select('currency_code')
            ->selectRaw("SUM(CASE WHEN status = 'paid' THEN amount_minor ELSE 0 END) as paid_total_minor")
            ->selectRaw("SUM(CASE WHEN status = 'approved' THEN amount_minor ELSE 0 END) as approved_unpaid_total_minor")
            ->groupBy('currency_code')->get();

        return response()->json([
            'expenses' => $expenses,
            'totals_by_currency' => $totals,
            'categories' => self::CATEGORIES,
            'notice' => 'Approval posts a balanced expense/payable journal. Only an exact outgoing bank statement match clears the payable and marks an expense paid; the uploaded CSV itself is not bank-authenticated. Provider settlement fees must not be entered twice.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'description' => ['required', 'string', 'min:3', 'max:500'],
            'vendor_name' => ['nullable', 'string', 'max:160'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999999'],
            'currency_code' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'reference' => ['nullable', 'string', 'max:120'],
            'expense_date' => ['required', 'date'],
            'evidence_note' => ['nullable', 'string', 'max:4000'],
        ]);

        $expense = DB::transaction(function () use ($data, $request): OperatingExpense {
            $expense = OperatingExpense::create([...$data, 'currency_code' => strtoupper($data['currency_code']), 'status' => 'pending_review', 'created_by' => $request->user()->id]);
            OperatingExpenseEvent::create(['expense_id' => $expense->id, 'event_type' => 'submitted', 'to_status' => 'pending_review', 'note' => $data['evidence_note'] ?? null, 'actor_id' => $request->user()->id]);
            return $expense;
        });

        return response()->json(['message' => 'Expense submitted for approval; no ledger entry or payment was created.', 'expense' => $expense], 201);
    }

    public function review(Request $request, OperatingExpense $expense): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approved', 'rejected'])], 'note' => ['required', 'string', 'min:5', 'max:2000']]);
        $expense = DB::transaction(function () use ($data, $request, $expense): OperatingExpense {
            $row = OperatingExpense::query()->lockForUpdate()->findOrFail($expense->id);
            abort_unless($row->status === 'pending_review', 409, 'Only pending expenses can be reviewed.');
            abort_if($row->created_by === $request->user()->id, 403, 'The submitter cannot approve their own expense.');
            $from = $row->status;
            $row->forceFill(['status' => $data['decision'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
            if ($data['decision'] === 'approved') {
                app(OperatingExpenseLedgerPostingService::class)->recordApproval($row);
            }
            OperatingExpenseEvent::create(['expense_id' => $row->id, 'event_type' => 'reviewed', 'from_status' => $from, 'to_status' => $data['decision'], 'note' => $data['note'], 'actor_id' => $request->user()->id]);
            return $row;
        });
        return response()->json(['message' => $data['decision'] === 'approved' ? 'Expense approved and a balanced expense/payable journal was posted.' : 'Expense rejected; no ledger journal was posted.', 'expense' => $expense]);
    }

    public function importBankPayments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bank_account_ref' => ['required', 'string', 'max:128'],
            'statement' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
        ]);

        $file = $data['statement'];
        $hash = hash_file('sha256', $file->getRealPath());
        if (\App\Models\OperatingExpenseBankMatch::query()->where('statement_file_sha256', $hash)->exists()) {
            return response()->json(['message' => 'This exact expense payment statement has already been imported.'], 409);
        }

        $handle = fopen($file->getRealPath(), 'rb');
        if ($handle === false) return response()->json(['message' => 'The bank statement could not be read.'], 422);

        $headers = ['bank_transaction_reference', 'expense_reference', 'debit_amount_minor', 'currency_code', 'value_date'];
        $records = []; $seen = [];
        try {
            $actual = fgetcsv($handle);
            $actual = is_array($actual) ? array_map(fn ($v) => strtolower(trim((string) $v)), $actual) : [];
            if ($actual !== $headers) {
                return response()->json(['message' => 'CSV columns must be: '.implode(',', $headers), 'required_headers' => $headers], 422);
            }
            while (($values = fgetcsv($handle)) !== false) {
                if ($values === [null] || $values === []) continue;
                if (count($values) !== count($headers)) return response()->json(['message' => 'A CSV row has an unexpected number of columns.', 'row' => count($records) + 2], 422);
                $row = array_combine($headers, array_map(fn ($v) => trim((string) $v), $values));
                if ($row['bank_transaction_reference'] === '' || strlen($row['bank_transaction_reference']) > 191
                    || $row['expense_reference'] === '' || strlen($row['expense_reference']) > 120
                    || isset($seen[$row['bank_transaction_reference']])
                    || !preg_match('/^[1-9][0-9]{0,14}$/', $row['debit_amount_minor'])
                    || !preg_match('/^[A-Z]{3}$/', $row['currency_code'])) {
                    return response()->json(['message' => 'A bank debit row contains invalid or duplicate data.', 'row' => count($records) + 2], 422);
                }
                try { $date = $row['value_date'] === '' ? null : \Carbon\CarbonImmutable::parse($row['value_date'])->toDateString(); }
                catch (\Throwable) { return response()->json(['message' => 'A bank value date is invalid.', 'row' => count($records) + 2], 422); }
                $seen[$row['bank_transaction_reference']] = true;
                $records[] = [...$row, 'debit_amount_minor' => (int) $row['debit_amount_minor'], 'value_date' => $date];
                if (count($records) > 5000) return response()->json(['message' => 'A statement may contain no more than 5,000 rows.'], 422);
            }
        } finally { fclose($handle); }
        if ($records === []) return response()->json(['message' => 'The statement contains no debit rows.'], 422);

        $result = DB::transaction(function () use ($data, $records, $hash, $request): array {
            $matched = 0;
            $rows = [];
            foreach ($records as $record) {
                $candidates = OperatingExpense::query()->where('reference', $record['expense_reference'])->get();
                $issues = []; $expense = null;
                if ($candidates->count() !== 1) {
                    $issues[] = $candidates->isEmpty() ? 'expense_reference_not_found' : 'expense_reference_ambiguous';
                } else {
                    $candidate = $candidates->first();
                    if ($candidate->status !== 'approved') $issues[] = 'expense_not_approved_or_already_paid';
                    if ((int) $candidate->amount_minor !== $record['debit_amount_minor']) $issues[] = 'debit_amount_mismatch';
                    if ($candidate->currency_code !== $record['currency_code']) $issues[] = 'currency_mismatch';
                    if ($issues === []) {
                        // Re-check after acquiring the row lock: another import may have paid
                        // this expense after the initial candidate query.
                        $lockedExpense = OperatingExpense::query()->lockForUpdate()->findOrFail($candidate->id);
                        if ($lockedExpense->status !== 'approved') {
                            $issues[] = 'expense_not_approved_or_already_paid';
                        } else {
                            $expense = $lockedExpense;
                        }
                    }
                }

                $match = \App\Models\OperatingExpenseBankMatch::query()->create([
                    'bank_account_ref' => $data['bank_account_ref'],
                    'bank_transaction_reference' => $record['bank_transaction_reference'],
                    'statement_file_sha256' => $hash,
                    'expense_id' => $expense?->id,
                    'debit_amount_minor' => $record['debit_amount_minor'],
                    'currency_code' => $record['currency_code'],
                    'value_date' => $record['value_date'],
                    'match_status' => $issues === [] ? 'matched' : 'review_required',
                    'issues' => $issues,
                    'recorded_by' => $request->user()->id,
                    'matched_at' => $issues === [] ? now() : null,
                ]);

                if ($expense !== null) {
                    $now = now();
                    $journal = \App\Models\PaymentLedgerJournal::query()->create([
                        'journal_number' => 'CH-EXPPAY-'.$match->id,
                        'source_type' => 'operating_expense_bank_payment',
                        'source_id' => $match->id,
                        'currency_code' => $expense->currency_code,
                        'effective_at' => $record['value_date'] ? \Carbon\CarbonImmutable::parse($record['value_date'])->startOfDay() : $now,
                        'recorded_at' => $now,
                        'status' => 'posted',
                        'metadata' => ['expense_id' => $expense->id, 'bank_account_ref' => $data['bank_account_ref'], 'bank_transaction_reference' => $record['bank_transaction_reference']],
                    ]);
                    $journal->postings()->createMany([
                        ['account_code' => 'operating_expenses_payable', 'direction' => 'debit', 'amount_minor' => $expense->amount_minor, 'currency_code' => $expense->currency_code, 'created_at' => $now],
                        ['account_code' => 'bank_cash', 'direction' => 'credit', 'amount_minor' => $expense->amount_minor, 'currency_code' => $expense->currency_code, 'created_at' => $now],
                    ]);
                    $expense->forceFill([
                        'status' => 'paid',
                        'paid_at' => $record['value_date'] ?? now()->toDateString(),
                        'payment_reference' => $record['bank_transaction_reference'],
                        'evidence_note' => 'Matched to uploaded bank debit statement; source CSV hash '.$hash,
                        'paid_recorded_by' => $request->user()->id,
                    ])->save();
                    OperatingExpenseEvent::create([
                        'expense_id' => $expense->id,
                        'event_type' => 'bank_payment_matched',
                        'from_status' => 'approved',
                        'to_status' => 'paid',
                        'note' => 'Bank transaction '.$record['bank_transaction_reference'].' matched for '.$record['debit_amount_minor'].' '.$record['currency_code'].'.',
                        'actor_id' => $request->user()->id,
                    ]);
                    $matched++;
                }
                $rows[] = $match;
            }
            return ['matched_count' => $matched, 'review_count' => count($records) - $matched, 'rows' => $rows];
        }, 3);

        return response()->json([
            'message' => 'Expense bank debit statement imported. Exact matches posted payable-to-bank journals; unmatched rows remain for review.',
            'matched_count' => $result['matched_count'],
            'review_count' => $result['review_count'],
            'rows' => $result['rows'],
            'notice' => 'Matching verifies the uploaded CSV against the expense reference, amount and currency; it does not authenticate the bank file with the bank. Use statements obtained directly from the bank and retain the original evidence.',
        ], 201);
    }

    public function recordPayment(Request $request, OperatingExpense $expense): JsonResponse
    {
        return response()->json([
            'message' => 'Manual payment marking is disabled. Import an outgoing bank debit statement so the expense reference, amount and currency can be matched before the payable is cleared.',
        ], 409);
    }
}

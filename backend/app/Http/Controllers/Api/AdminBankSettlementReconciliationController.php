<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankStatementBatch;
use App\Models\ProviderSettlementBatch;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class AdminBankSettlementReconciliationController extends Controller
{
    private const HEADERS = ['bank_transaction_reference', 'settlement_reference', 'credit_amount_minor', 'currency_code', 'value_date'];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $batches = BankStatementBatch::query()->with('uploader:id,name')->withCount('rows')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->latest()->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'data' => $batches,
            'notice' => 'Bank statement imports are read-only evidence. They do not post cash, alter provider settlements or change accounting balances.',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:120'],
            'bank_account_ref' => ['required', 'string', 'max:128'],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'statement' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
        ]);

        $file = $data['statement'];
        $hash = hash_file('sha256', $file->getRealPath());
        if (BankStatementBatch::query()->where('bank_account_ref', $data['bank_account_ref'])->where('file_sha256', $hash)->exists()) {
            return response()->json(['message' => 'This exact bank statement file has already been imported for this bank account.'], 409);
        }

        $handle = fopen($file->getRealPath(), 'rb');
        if ($handle === false) return response()->json(['message' => 'The bank statement file could not be read.'], 422);

        try {
            $headers = fgetcsv($handle);
            if (! is_array($headers)) return response()->json(['message' => 'The bank statement file is empty.'], 422);
            $headers = array_map(fn ($v) => strtolower(trim((string) $v)), $headers);
            if ($headers !== self::HEADERS) {
                return response()->json(['message' => 'CSV columns do not match the required bank statement format.', 'required_headers' => self::HEADERS], 422);
            }

            $records = []; $references = [];
            while (($values = fgetcsv($handle)) !== false) {
                if ($values === [null] || $values === []) continue;
                if (count($values) !== count(self::HEADERS)) return response()->json(['message' => 'A CSV row has an unexpected number of columns.', 'row' => count($records) + 2], 422);
                $item = array_combine(self::HEADERS, array_map(fn ($v) => trim((string) $v), $values));
                if ($item['bank_transaction_reference'] === '' || strlen($item['bank_transaction_reference']) > 191
                    || $item['settlement_reference'] === '' || strlen($item['settlement_reference']) > 191
                    || isset($references[$item['bank_transaction_reference']])
                    || ! preg_match('/^(0|[1-9][0-9]{0,14})$/', $item['credit_amount_minor'])
                    || (int) $item['credit_amount_minor'] < 1
                    || $item['currency_code'] !== $data['currency_code']) {
                    return response()->json(['message' => 'A bank row has a missing or duplicate reference, invalid credit amount, or mismatched currency.', 'row' => count($records) + 2], 422);
                }
                try {
                    $valueDate = $item['value_date'] === '' ? null : CarbonImmutable::parse($item['value_date']);
                } catch (Throwable) {
                    return response()->json(['message' => 'A bank value date is invalid.', 'row' => count($records) + 2], 422);
                }
                $references[$item['bank_transaction_reference']] = true;
                $records[] = [...$item, 'credit_amount_minor' => (int) $item['credit_amount_minor'], 'value_date' => $valueDate];
                if (count($records) > 5000) return response()->json(['message' => 'A bank statement may contain no more than 5,000 rows.'], 422);
            }
        } finally {
            fclose($handle);
        }
        if ($records === []) return response()->json(['message' => 'The bank statement contains no credit rows.'], 422);

        $batch = DB::transaction(function () use ($data, $file, $hash, $request, $records): BankStatementBatch {
            $batch = BankStatementBatch::query()->create([
                'bank_name' => $data['bank_name'],
                'bank_account_ref' => $data['bank_account_ref'],
                'currency_code' => $data['currency_code'],
                'original_filename' => substr($file->getClientOriginalName(), 0, 191),
                'file_sha256' => $hash,
                'uploaded_by' => $request->user()?->id,
                'row_count' => count($records),
            ]);
            $matched = 0;
            foreach ($records as $record) {
                $candidates = ProviderSettlementBatch::query()
                    ->where('currency_code', $record['currency_code'])
                    ->whereHas('rows', fn ($q) => $q->where('settlement_reference', $record['settlement_reference']))
                    ->with(['rows' => fn ($q) => $q->where('settlement_reference', $record['settlement_reference'])])
                    ->get();
                $issues = []; $providerBatchId = null;
                if ($candidates->isEmpty()) {
                    $issues[] = 'provider_settlement_not_found';
                } elseif ($candidates->count() > 1) {
                    $issues[] = 'settlement_reference_ambiguous_across_provider_batches';
                } else {
                    $candidate = $candidates->first();
                    $expected = (int) $candidate->rows->sum('net_amount_minor');
                    if ($expected !== $record['credit_amount_minor']) {
                        $issues[] = 'bank_credit_amount_mismatch';
                    } else {
                        $providerBatchId = $candidate->id;
                    }
                }
                $status = $issues === [] ? 'matched' : 'review_required';
                if ($status === 'matched') $matched++;
                $batch->rows()->create([
                    'provider_settlement_batch_id' => $providerBatchId,
                    'bank_transaction_reference' => $record['bank_transaction_reference'],
                    'settlement_reference' => $record['settlement_reference'],
                    'credit_amount_minor' => $record['credit_amount_minor'],
                    'currency_code' => $record['currency_code'],
                    'value_date' => $record['value_date'],
                    'reconciliation_status' => $status,
                    'issues' => $issues,
                ]);
            }
            $batch->forceFill(['matched_count' => $matched, 'review_count' => count($records) - $matched])->save();
            return $batch;
        }, 3);

        return response()->json([
            'message' => 'Bank statement imported for provider settlement matching.',
            'data' => $batch->loadCount('rows'),
            'notice' => 'A bank credit is matched only when exactly one provider settlement batch contains the settlement reference and the bank credit equals the sum of its net settlement rows in the same currency. No ledger or cash balance is posted.',
        ], 201);
    }

    public function show(BankStatementBatch $batch): JsonResponse
    {
        return response()->json([
            'data' => $batch->load(['uploader:id,name'])->loadCount('rows'),
            'rows' => $batch->rows()->with('providerSettlementBatch:id,provider_code,merchant_account_ref,environment,currency_code,net_total_minor')->orderBy('id')->paginate(100),
        ]);
    }
}

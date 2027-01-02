<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentAttempt;
use App\Models\PaymentProviderAccount;
use App\Models\ProviderSettlementBatch;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class AdminProviderSettlementController extends Controller
{
    private const HEADERS = [
        'provider_reference', 'settlement_reference', 'gross_amount_minor',
        'fee_amount_minor', 'net_amount_minor', 'currency_code', 'settled_at',
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'provider_code' => ['sometimes', 'string', 'max:64'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'environment' => ['sometimes', Rule::in(['sandbox', 'live'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $batches = ProviderSettlementBatch::query()
            ->with('uploader:id,name')
            ->withCount('rows')
            ->when($filters['provider_code'] ?? null, fn ($q, $v) => $q->where('provider_code', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('currency_code', strtoupper($v)))
            ->when($filters['environment'] ?? null, fn ($q, $v) => $q->where('environment', $v))
            ->latest()
            ->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'data' => $batches,
            'notice' => 'Imported settlement statements are evidence for reconciliation only. Import never changes payment attempts, orders, refunds, wallets or ledger postings.',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider_code' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            'merchant_account_ref' => ['required', 'string', 'max:128'],
            'environment' => ['required', Rule::in(['sandbox', 'live'])],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'statement' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
        ]);

        $account = PaymentProviderAccount::query()
            ->where('provider_code', $data['provider_code'])
            ->where('merchant_account_ref', $data['merchant_account_ref'])
            ->where('environment', $data['environment'])
            ->first();

        if (! $account || $account->settlement_currency !== $data['currency_code']) {
            return response()->json(['message' => 'No registered provider account matches this provider, merchant reference, environment and settlement currency.'], 422);
        }

        $file = $data['statement'];
        $hash = hash_file('sha256', $file->getRealPath());
        if (ProviderSettlementBatch::query()->where([
            'provider_code' => $data['provider_code'],
            'merchant_account_ref' => $data['merchant_account_ref'],
            'environment' => $data['environment'],
            'file_sha256' => $hash,
        ])->exists()) {
            return response()->json(['message' => 'This exact statement file has already been imported for this provider account.'], 409);
        }

        $handle = fopen($file->getRealPath(), 'rb');
        if ($handle === false) {
            return response()->json(['message' => 'The statement file could not be read.'], 422);
        }

        try {
            $headers = fgetcsv($handle);
            if (! is_array($headers)) {
                return response()->json(['message' => 'The statement file is empty.'], 422);
            }
            $headers = array_map(fn ($value) => strtolower(trim((string) $value)), $headers);
            if ($headers !== self::HEADERS) {
                return response()->json([
                    'message' => 'CSV columns do not match the required settlement statement format.',
                    'required_headers' => self::HEADERS,
                ], 422);
            }

            $records = [];
            $references = [];
            $grossTotal = 0; $feeTotal = 0; $netTotal = 0;
            while (($values = fgetcsv($handle)) !== false) {
                if ($values === [null] || $values === []) continue;
                if (count($values) !== count(self::HEADERS)) {
                    return response()->json(['message' => 'A CSV row has an unexpected number of columns.', 'row' => count($records) + 2], 422);
                }
                $item = array_combine(self::HEADERS, array_map(fn ($v) => trim((string) $v), $values));
                $reference = $item['provider_reference'];
                foreach (['gross_amount_minor', 'fee_amount_minor', 'net_amount_minor'] as $amountField) {
                    if (! preg_match('/^(0|[1-9][0-9]{0,14})$/', $item[$amountField])) {
                        return response()->json(['message' => 'Amounts must be non-negative integer minor units.', 'row' => count($records) + 2], 422);
                    }
                }
                if ($reference === '' || strlen($reference) > 191 || isset($references[$reference])
                    || $item['currency_code'] !== $data['currency_code']) {
                    return response()->json(['message' => 'Provider reference is missing or duplicated, or a row currency does not match the selected settlement currency.', 'row' => count($records) + 2], 422);
                }
                $gross = (int) $item['gross_amount_minor'];
                $fee = (int) $item['fee_amount_minor'];
                $net = (int) $item['net_amount_minor'];
                if ($gross < 1 || $fee > $gross || $gross - $fee !== $net) {
                    return response()->json(['message' => 'Each row must satisfy gross minus fee equals net, with a positive gross amount.', 'row' => count($records) + 2], 422);
                }
                try {
                    $settledAt = $item['settled_at'] === '' ? null : CarbonImmutable::parse($item['settled_at']);
                } catch (Throwable) {
                    return response()->json(['message' => 'A settlement date is invalid.', 'row' => count($records) + 2], 422);
                }
                $references[$reference] = true;
                $records[] = [
                    ...$item, 'gross_amount_minor' => $gross, 'fee_amount_minor' => $fee,
                    'net_amount_minor' => $net, 'settled_at' => $settledAt,
                ];
                $grossTotal += $gross; $feeTotal += $fee; $netTotal += $net;
                if (count($records) > 5000) {
                    return response()->json(['message' => 'A statement may contain no more than 5,000 rows.'], 422);
                }
            }
        } finally {
            fclose($handle);
        }

        if ($records === []) {
            return response()->json(['message' => 'The statement contains no transaction rows.'], 422);
        }

        $batch = DB::transaction(function () use ($data, $file, $hash, $request, $records, $grossTotal, $feeTotal, $netTotal): ProviderSettlementBatch {
            $batch = ProviderSettlementBatch::query()->create([
                'provider_code' => $data['provider_code'],
                'merchant_account_ref' => $data['merchant_account_ref'],
                'environment' => $data['environment'],
                'currency_code' => $data['currency_code'],
                'original_filename' => substr($file->getClientOriginalName(), 0, 191),
                'file_sha256' => $hash,
                'uploaded_by' => $request->user()?->id,
                'row_count' => count($records),
                'gross_total_minor' => $grossTotal,
                'fee_total_minor' => $feeTotal,
                'net_total_minor' => $netTotal,
            ]);

            $matched = 0;
            foreach ($records as $record) {
                $attempt = PaymentAttempt::query()
                    ->where('provider_code', $data['provider_code'])
                    ->where('merchant_account_ref', $data['merchant_account_ref'])
                    ->where('environment', $data['environment'])
                    ->where('provider_reference', $record['provider_reference'])
                    ->first();

                $issues = [];
                if (! $attempt) {
                    $issues[] = 'payment_attempt_not_found';
                } else {
                    if ($attempt->currency_code !== $record['currency_code']) $issues[] = 'currency_mismatch';
                    if ((int) $attempt->amount_minor !== $record['gross_amount_minor']) $issues[] = 'gross_amount_mismatch';
                    if ($attempt->status->value !== 'succeeded') $issues[] = 'payment_not_recorded_as_succeeded';
                }
                $status = $issues === [] ? 'matched' : 'review_required';
                if ($status === 'matched') $matched++;
                $batch->rows()->create([
                    'payment_attempt_id' => $attempt?->id,
                    'provider_reference' => $record['provider_reference'],
                    'settlement_reference' => $record['settlement_reference'] ?: null,
                    'gross_amount_minor' => $record['gross_amount_minor'],
                    'fee_amount_minor' => $record['fee_amount_minor'],
                    'net_amount_minor' => $record['net_amount_minor'],
                    'currency_code' => $record['currency_code'],
                    'settled_at' => $record['settled_at'],
                    'reconciliation_status' => $status,
                    'issues' => $issues,
                ]);
            }
            $batch->forceFill(['matched_count' => $matched, 'review_count' => count($records) - $matched])->save();

            return $batch;
        }, 3);

        return response()->json([
            'message' => 'Provider settlement statement imported for review.',
            'data' => $batch->loadCount('rows'),
            'notice' => 'Import is read-only. Matching compares provider reference, gross amount, currency and recorded payment success. Provider fees and net settlement are stored as statement evidence; no ledger or bank balance is posted.',
        ], 201);
    }

    public function show(ProviderSettlementBatch $batch): JsonResponse
    {
        return response()->json([
            'data' => $batch->load(['uploader:id,name'])->loadCount('rows'),
            'rows' => $batch->rows()->with('paymentAttempt:id,order_id,provider_reference,amount_minor,currency_code,status')->orderBy('id')->paginate(100),
        ]);
    }
}

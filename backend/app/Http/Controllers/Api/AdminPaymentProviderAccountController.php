<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentProviderAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminPaymentProviderAccountController extends Controller
{
    private const STATUSES = [
        'candidate',
        'documentation_reviewed',
        'commercially_eligible',
        'sandbox_eligible',
        'sandbox_tested',
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'country_code' => ['sometimes', 'string', 'size:2'],
            'environment' => ['sometimes', Rule::in(['sandbox', 'live'])],
            'provider_code' => ['sometimes', 'string', 'max:64'],
        ]);

        $accounts = PaymentProviderAccount::query()
            ->with('reviewer:id,name')
            ->when($filters['country_code'] ?? null, fn ($query, string $country) => $query->where('country_code', strtoupper($country)))
            ->when($filters['environment'] ?? null, fn ($query, string $environment) => $query->where('environment', $environment))
            ->when($filters['provider_code'] ?? null, fn ($query, string $provider) => $query->where('provider_code', $provider))
            ->orderBy('country_code')
            ->orderBy('provider_code')
            ->orderBy('environment')
            ->get();

        return response()->json([
            'data' => $accounts,
            'notice' => 'Registry metadata only. It contains no provider credentials and does not connect, enable or initiate payments. Live approval and connected states cannot be set through this registry.',
            'allowed_onboarding_statuses' => self::STATUSES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider_code' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            'display_name' => ['required', 'string', 'max:120'],
            'country_code' => ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/'],
            'environment' => ['required', Rule::in(['sandbox', 'live'])],
            'merchant_account_ref' => ['required', 'string', 'max:128'],
            'settlement_currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'presentment_currencies' => ['required', 'array', 'min:1', 'max:20'],
            'presentment_currencies.*' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/', 'distinct'],
            'onboarding_status' => ['sometimes', Rule::in(self::STATUSES)],
            'evidence_note' => ['nullable', 'string', 'max:4000'],
        ]);

        $account = PaymentProviderAccount::query()->create([
            ...$data,
            'onboarding_status' => $data['onboarding_status'] ?? 'candidate',
            'is_enabled' => false,
            'reviewed_by' => $request->user()?->id,
            'reviewed_at' => now(),
        ]);

        return response()->json([
            'message' => 'Provider account metadata saved. Payment execution remains disabled.',
            'data' => $account->load('reviewer:id,name'),
        ], 201);
    }

    public function update(Request $request, PaymentProviderAccount $paymentProviderAccount): JsonResponse
    {
        $data = $request->validate([
            'display_name' => ['sometimes', 'required', 'string', 'max:120'],
            'settlement_currency' => ['sometimes', 'required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'presentment_currencies' => ['sometimes', 'required', 'array', 'min:1', 'max:20'],
            'presentment_currencies.*' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/', 'distinct'],
            'onboarding_status' => ['sometimes', Rule::in(self::STATUSES)],
            'evidence_note' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ]);

        $paymentProviderAccount->fill($data);
        $paymentProviderAccount->is_enabled = false;
        $paymentProviderAccount->reviewed_by = $request->user()?->id;
        $paymentProviderAccount->reviewed_at = now();
        $paymentProviderAccount->save();

        return response()->json([
            'message' => 'Provider account metadata updated. Execution remains disabled.',
            'data' => $paymentProviderAccount->fresh()->load('reviewer:id,name'),
        ]);
    }
}

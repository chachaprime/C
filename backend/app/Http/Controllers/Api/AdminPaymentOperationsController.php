<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentAttempt;
use App\Models\PaymentRefundRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminPaymentOperationsController extends Controller
{
    public function attempts(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'requires_action', 'processing', 'succeeded', 'failed', 'cancelled', 'expired', 'needs_review'])],
            'provider_code' => ['sometimes', 'string', 'max:64'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'environment' => ['sometimes', Rule::in(['sandbox', 'live'])],
            'order_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PaymentAttempt::query()
            ->with(['order:id,order_number,status,payment_status,currency_code,grand_total', 'refunds:id,refund_number,payment_attempt_id,amount_minor,currency_code,status,provider_refund_reference,requested_at,processed_at'])
            ->when($filters['status'] ?? null, fn ($q, string $value) => $q->where('status', $value))
            ->when($filters['provider_code'] ?? null, fn ($q, string $value) => $q->where('provider_code', $value))
            ->when($filters['currency_code'] ?? null, fn ($q, string $value) => $q->where('currency_code', strtoupper($value)))
            ->when($filters['environment'] ?? null, fn ($q, string $value) => $q->where('environment', $value))
            ->when($filters['order_id'] ?? null, fn ($q, int $value) => $q->where('order_id', $value))
            ->latest('id');

        $summary = [
            'total' => (clone $query)->count(),
            'pending' => (clone $query)->where('status', 'pending')->count(),
            'processing' => (clone $query)->where('status', 'processing')->count(),
            'succeeded' => (clone $query)->where('status', 'succeeded')->count(),
            'failed' => (clone $query)->where('status', 'failed')->count(),
            'needs_review' => (clone $query)->where('status', 'needs_review')->count(),
        ];

        return response()->json([
            'data' => $query->paginate($filters['per_page'] ?? 25),
            'summary' => $summary,
            'notice' => 'Read-only operational view. Provider status is not changed and no payment, refund, wallet or ledger action is initiated.',
        ]);
    }

    public function refunds(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['requested', 'processing', 'succeeded', 'failed', 'cancelled', 'needs_review'])],
            'provider_code' => ['sometimes', 'string', 'max:64'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PaymentRefundRequest::query()
            ->with([
                'order:id,order_number,status,payment_status,currency_code',
                'paymentAttempt:id,provider_code,merchant_account_ref,environment,provider_reference,status',
                'requester:id,name',
            ])
            ->when($filters['status'] ?? null, fn ($q, string $value) => $q->where('status', $value))
            ->when($filters['currency_code'] ?? null, fn ($q, string $value) => $q->where('currency_code', strtoupper($value)))
            ->when($filters['provider_code'] ?? null, fn ($q, string $value) => $q->whereHas('paymentAttempt', fn ($attempt) => $attempt->where('provider_code', $value)))
            ->latest('id');

        $summary = [
            'total' => (clone $query)->count(),
            'requested' => (clone $query)->where('status', 'requested')->count(),
            'processing' => (clone $query)->where('status', 'processing')->count(),
            'succeeded' => (clone $query)->where('status', 'succeeded')->count(),
            'failed' => (clone $query)->where('status', 'failed')->count(),
            'needs_review' => (clone $query)->where('status', 'needs_review')->count(),
        ];

        return response()->json([
            'data' => $query->paginate($filters['per_page'] ?? 25),
            'summary' => $summary,
            'notice' => 'Read-only refund register. This endpoint does not submit refunds to providers or change payment/order/ledger state.',
        ]);
    }
}

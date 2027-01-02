<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Payments\PaymentAttemptOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerPaymentAttemptController extends Controller
{
    public function store(
        Request $request,
        Order $order,
        PaymentAttemptOrchestrator $orchestrator,
    ): JsonResponse {
        abort_unless((int) $order->user_id === (int) $request->user()->id, 404);

        if ($order->payment_method !== 'payfast_pk') {
            throw ValidationException::withMessages([
                'payment_method' => ['A PayFast payment attempt can only be started for an order created with PayFast as its payment method.'],
            ]);
        }

        $data = $request->validate([
            'provider_code' => ['required', 'string', Rule::in(['payfast_pk'])],
            'idempotency_key' => ['sometimes', 'string', 'min:8', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]*$/'],
        ]);

        $idempotencyKey = $request->header('Idempotency-Key') ?: ($data['idempotency_key'] ?? null);

        if (! is_string($idempotencyKey) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/', $idempotencyKey)) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['Provide a valid Idempotency-Key header (8–128 safe characters).'],
            ]);
        }

        if (
            ! (bool) config('payfast.enabled', false)
            || config('payfast.mode') !== 'sandbox'
            || blank(config('payfast.merchant_id'))
            || blank(config('payfast.secured_key'))
        ) {
            return response()->json([
                'message' => 'This payment provider is not configured for sandbox attempt reservation.',
                'provider_code' => 'payfast_pk',
                'checkout_started' => false,
            ], 422);
        }

        $attempt = $orchestrator->reserve(
            $order,
            'payfast_pk',
            'payfast-pk-default',
            'sandbox',
            $idempotencyKey,
        );

        return response()->json([
            'message' => 'Payment attempt reserved. Provider checkout has not been started.',
            'attempt' => [
                'id' => $attempt->id,
                'order_id' => $attempt->order_id,
                'provider_code' => $attempt->provider_code,
                'environment' => $attempt->environment,
                'amount_minor' => $attempt->amount_minor,
                'currency_code' => $attempt->currency_code,
                'status' => $attempt->status->value,
                'checkout_url' => null,
                'created_at' => $attempt->created_at,
            ],
            'checkout_started' => false,
        ], 202);
    }
}

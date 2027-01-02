<?php

namespace App\Services\Payments;

use App\Data\Payments\PaymentAttemptStatus;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PaymentLedgerJournal;
use App\Models\PaymentRefundRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class PaymentRefundService
{
    /**
     * Reserve a refund amount against a settled payment. Pending and processing
     * requests reserve funds too, preventing concurrent over-refunds.
     */
    public function request(
        int $paymentAttemptId,
        int $amountMinor,
        string $currencyCode,
        string $idempotencyKey,
        ?int $requestedBy = null,
        ?string $reasonCode = null,
        ?string $reason = null,
    ): PaymentRefundRequest {
        if ($amountMinor < 1 || ! preg_match('/^[A-Z]{3}$/', $currencyCode)
            || $idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new InvalidArgumentException('Refund amount, currency or idempotency key is invalid.');
        }

        return DB::transaction(function () use (
            $paymentAttemptId, $amountMinor, $currencyCode, $idempotencyKey,
            $requestedBy, $reasonCode, $reason
        ): PaymentRefundRequest {
            $attempt = PaymentAttempt::query()->whereKey($paymentAttemptId)->lockForUpdate()->firstOrFail();
            $order = Order::query()->whereKey($attempt->order_id)->lockForUpdate()->firstOrFail();

            $existing = PaymentRefundRequest::query()
                ->where('payment_attempt_id', $attempt->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                if ((int) $existing->amount_minor !== $amountMinor
                    || ! hash_equals((string) $existing->currency_code, $currencyCode)) {
                    throw new InvalidArgumentException('Refund idempotency key was already used for different refund details.');
                }

                return $existing;
            }

            if ($attempt->status !== PaymentAttemptStatus::Succeeded
                || ! in_array(strtolower((string) $order->payment_status), ['paid', 'partially_refunded'], true)
                || ! hash_equals((string) $attempt->currency_code, $currencyCode)
                || $amountMinor > (int) $attempt->amount_minor) {
                throw new InvalidArgumentException('Refund must match a successfully settled payment and its currency.');
            }

            $reserved = (int) PaymentRefundRequest::query()
                ->where('payment_attempt_id', $attempt->id)
                ->whereIn('status', ['requested', 'processing', 'succeeded'])
                ->sum('amount_minor');

            if ($reserved + $amountMinor > (int) $attempt->amount_minor) {
                throw new InvalidArgumentException('Refund amount exceeds the remaining refundable balance.');
            }

            $now = now();
            $refund = PaymentRefundRequest::query()->create([
                'refund_number' => 'CH-REF-'.Str::upper(Str::random(16)),
                'order_id' => $order->id,
                'payment_attempt_id' => $attempt->id,
                'requested_by' => $requestedBy,
                'amount_minor' => $amountMinor,
                'currency_code' => $currencyCode,
                'status' => 'requested',
                'idempotency_key' => $idempotencyKey,
                'reason_code' => $reasonCode,
                'reason' => $reason,
                'requested_at' => $now,
            ]);

            return $refund;
        }, attempts: 3);
    }

    /**
     * Apply an outcome only after the provider adapter has authenticated the
     * refund response or webhook. This method does not call a payment gateway.
     */
    public function recordVerifiedOutcome(
        int $refundRequestId,
        bool $succeeded,
        ?string $providerRefundReference = null,
        ?string $failureCode = null,
    ): PaymentRefundRequest {
        return DB::transaction(function () use (
            $refundRequestId, $succeeded, $providerRefundReference, $failureCode
        ): PaymentRefundRequest {
            $refund = PaymentRefundRequest::query()->whereKey($refundRequestId)->lockForUpdate()->firstOrFail();
            $attempt = PaymentAttempt::query()->whereKey($refund->payment_attempt_id)->lockForUpdate()->firstOrFail();
            $order = Order::query()->whereKey($refund->order_id)->lockForUpdate()->firstOrFail();

            if ($refund->status === 'succeeded') {
                return $refund;
            }

            if (! in_array($refund->status, ['requested', 'processing'], true)) {
                throw new InvalidArgumentException('Only an open refund request can receive a provider outcome.');
            }

            if ($succeeded && ($providerRefundReference === null || trim($providerRefundReference) === '')) {
                throw new InvalidArgumentException('A verified successful refund must include its provider reference.');
            }

            $now = now();
            $refund->forceFill([
                'status' => $succeeded ? 'succeeded' : 'failed',
                'provider_refund_reference' => $providerRefundReference,
                'failure_code' => $succeeded ? null : ($failureCode ?? 'provider_refund_failed'),
                'processed_at' => $now,
            ])->save();

            if (! $succeeded) {
                return $refund->fresh();
            }

            $journal = PaymentLedgerJournal::query()->firstOrCreate(
                [
                    'source_type' => 'payment_refund',
                    'source_id' => $refund->id,
                ],
                [
                    'journal_number' => 'CH-REFUND-'.$refund->id,
                    'order_id' => $order->id,
                    'payment_attempt_id' => $attempt->id,
                    'provider_code' => $attempt->provider_code,
                    'merchant_account_ref' => $attempt->merchant_account_ref,
                    'provider_reference' => $providerRefundReference,
                    'currency_code' => $refund->currency_code,
                    'effective_at' => $now,
                    'recorded_at' => $now,
                    'status' => 'posted',
                    'metadata' => ['refund_request_id' => $refund->id],
                ],
            );

            if ($journal->wasRecentlyCreated) {
                $journal->postings()->createMany([
                    [
                        'account_code' => 'customer_funds_payable',
                        'direction' => 'debit',
                        'amount_minor' => $refund->amount_minor,
                        'currency_code' => $refund->currency_code,
                        'created_at' => $now,
                    ],
                    [
                        'account_code' => 'payment_gateway_clearing',
                        'direction' => 'credit',
                        'amount_minor' => $refund->amount_minor,
                        'currency_code' => $refund->currency_code,
                        'created_at' => $now,
                    ],
                ]);
            }

            $refundedTotal = (int) PaymentRefundRequest::query()
                ->where('payment_attempt_id', $attempt->id)
                ->where('status', 'succeeded')
                ->sum('amount_minor');

            $order->forceFill([
                'payment_status' => $refundedTotal >= (int) $attempt->amount_minor
                    ? 'refunded'
                    : 'partially_refunded',
            ])->save();

            return $refund->fresh();
        }, attempts: 3);
    }
}

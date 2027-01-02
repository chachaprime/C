<?php

namespace App\Services\Payments;

use App\Data\Payments\PaymentAttemptStatus;
use App\Models\Order;
use App\Models\PaymentAttempt;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PaymentAttemptOrchestrator
{
    /**
     * Reserve a payment attempt without contacting a provider or changing order state.
     * The caller must supply a fresh client idempotency key for each intentional retry.
     */
    public function reserve(
        Order|int $order,
        string $providerCode,
        string $merchantAccountRef,
        string $environment,
        string $idempotencyKey,
    ): PaymentAttempt {
        $orderId = $order instanceof Order ? $order->getKey() : $order;

        $this->validateIdentity($providerCode, $merchantAccountRef, $environment, $idempotencyKey);

        return DB::transaction(function () use (
            $orderId,
            $providerCode,
            $merchantAccountRef,
            $environment,
            $idempotencyKey,
        ): PaymentAttempt {
            $lockedOrder = Order::query()->whereKey($orderId)->lockForUpdate()->first();

            if (! $lockedOrder) {
                throw new DomainException('The order does not exist.');
            }

            if ($providerCode === 'payfast_pk' && $lockedOrder->payment_method !== 'payfast_pk') {
                throw new DomainException('A PayFast payment attempt can only be reserved for an order created with PayFast as its payment method.');
            }

            $amountMinor = $this->toMinorUnits($lockedOrder->grand_total, $lockedOrder->currency_code);
            $currencyCode = strtoupper((string) $lockedOrder->currency_code);

            $existing = PaymentAttempt::query()
                ->where('order_id', $lockedOrder->getKey())
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $sameRequest = $existing->provider_code === $providerCode
                    && $existing->merchant_account_ref === $merchantAccountRef
                    && $existing->environment === $environment
                    && $existing->amount_minor === $amountMinor
                    && $existing->currency_code === $currencyCode;

                if (! $sameRequest) {
                    throw new DomainException('This idempotency key was already used for a different payment request.');
                }

                return $existing;
            }

            if (strtolower((string) $lockedOrder->payment_status) !== 'unpaid') {
                throw new DomainException('Only unpaid orders can reserve a new payment attempt.');
            }

            if (strtolower((string) $lockedOrder->status) !== 'pending') {
                throw new DomainException('Only pending orders can reserve a new payment attempt.');
            }

            $blockingStatuses = [
                PaymentAttemptStatus::Pending->value,
                PaymentAttemptStatus::RequiresAction->value,
                PaymentAttemptStatus::Processing->value,
                PaymentAttemptStatus::NeedsReview->value,
            ];

            $activeAttempt = PaymentAttempt::query()
                ->where('order_id', $lockedOrder->getKey())
                ->whereIn('status', $blockingStatuses)
                ->lockForUpdate()
                ->first();

            if ($activeAttempt) {
                throw new DomainException('An active or review-required payment attempt already exists for this order.');
            }

            return PaymentAttempt::query()->create([
                'order_id' => $lockedOrder->getKey(),
                'provider_code' => $providerCode,
                'merchant_account_ref' => $merchantAccountRef,
                'environment' => $environment,
                'idempotency_key' => $idempotencyKey,
                'amount_minor' => $amountMinor,
                'currency_code' => $currencyCode,
                'status' => PaymentAttemptStatus::Pending,
            ]);
        }, 3);
    }

    /**
     * Current orders store totals as DECIMAL(14,2), so this boundary deliberately
     * accepts only two-decimal currencies until order money precision is generalized.
     */
    private function toMinorUnits(string|int|float $amount, string $currencyCode): int
    {
        $currencyCode = strtoupper($currencyCode);
        $zeroDecimal = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
        $threeDecimal = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

        if (in_array($currencyCode, $zeroDecimal, true) || in_array($currencyCode, $threeDecimal, true)) {
            throw new DomainException('This currency precision is not supported by the current two-decimal order schema.');
        }

        if (! preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            throw new DomainException('The order currency code is invalid.');
        }

        $decimal = (string) $amount;

        if (! preg_match('/^(0|[1-9][0-9]{0,11})\.([0-9]{2})$/', $decimal, $matches)) {
            throw new DomainException('The order total must be a positive two-decimal amount.');
        }

        $minor = ((int) $matches[1] * 100) + (int) $matches[2];

        if ($minor < 1) {
            throw new DomainException('The payment amount must be greater than zero.');
        }

        return $minor;
    }

    private function validateIdentity(
        string $providerCode,
        string $merchantAccountRef,
        string $environment,
        string $idempotencyKey,
    ): void {
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $providerCode)) {
            throw new InvalidArgumentException('Provider code must be a stable lowercase identifier.');
        }

        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $merchantAccountRef)) {
            throw new InvalidArgumentException('Merchant account reference is invalid.');
        }

        if (! in_array($environment, ['sandbox', 'live'], true)) {
            throw new InvalidArgumentException('Payment environment must be sandbox or live.');
        }

        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $idempotencyKey)) {
            throw new InvalidArgumentException('Idempotency key is invalid.');
        }
    }
}

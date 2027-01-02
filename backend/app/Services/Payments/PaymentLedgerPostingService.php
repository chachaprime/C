<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PaymentLedgerJournal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PaymentLedgerPostingService
{
    /**
     * Record the successful collection of one payment attempt exactly once.
     *
     * The gateway clearing debit and customer funds payable credit are equal
     * and use integer minor units. This service never calculates from floats.
     */
    public function recordSuccessfulCollection(PaymentAttempt $attempt, Order $order, int $sourceEventId): PaymentLedgerJournal
    {
        if ($attempt->status?->value !== 'succeeded'
            || strtolower((string) $order->payment_status) !== 'paid'
            || (int) $attempt->order_id !== (int) $order->id
            || $attempt->amount_minor < 1
            || ! hash_equals((string) $attempt->currency_code, (string) $order->currency_code)) {
            throw new InvalidArgumentException('Only a matching, successful and paid payment can be posted to the ledger.');
        }

        return DB::transaction(function () use ($attempt, $order, $sourceEventId): PaymentLedgerJournal {
            $existing = PaymentLedgerJournal::query()
                ->where('source_type', 'payment_attempt_settlement')
                ->where('source_id', $attempt->id)
                ->first();

            if ($existing !== null) {
                return $existing->load('postings');
            }

            $now = now();
            $journal = PaymentLedgerJournal::query()->create([
                'journal_number' => 'CH-PAY-'.$attempt->id,
                'source_type' => 'payment_attempt_settlement',
                'source_id' => $attempt->id,
                'order_id' => $order->id,
                'payment_attempt_id' => $attempt->id,
                'provider_code' => $attempt->provider_code,
                'merchant_account_ref' => $attempt->merchant_account_ref,
                'provider_reference' => $attempt->provider_reference,
                'currency_code' => $attempt->currency_code,
                'effective_at' => $attempt->provider_updated_at ?? $attempt->completed_at ?? $now,
                'recorded_at' => $now,
                'status' => 'posted',
                'metadata' => ['source_event_id' => $sourceEventId],
            ]);

            $journal->postings()->createMany([
                [
                    'account_code' => 'payment_gateway_clearing',
                    'direction' => 'debit',
                    'amount_minor' => $attempt->amount_minor,
                    'currency_code' => $attempt->currency_code,
                    'created_at' => $now,
                ],
                [
                    'account_code' => 'customer_funds_payable',
                    'direction' => 'credit',
                    'amount_minor' => $attempt->amount_minor,
                    'currency_code' => $attempt->currency_code,
                    'created_at' => $now,
                ],
            ]);

            return $journal->load('postings');
        }, attempts: 3);
    }
}

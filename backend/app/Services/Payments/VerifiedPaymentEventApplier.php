<?php

namespace App\Services\Payments;

use App\Data\Payments\PaymentAttemptStatus;
use App\Data\Payments\PaymentStatus;
use App\Data\Payments\WebhookProcessingState;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Services\Affiliates\AffiliateCommissionService;
use Illuminate\Support\Facades\DB;

final class VerifiedPaymentEventApplier
{
    public function __construct(
        private readonly PaymentLedgerPostingService $ledger,
        private readonly AffiliateCommissionService $affiliateCommissions,
    ) {}

    /**
     * Apply an authenticated, claimed webhook to one payment attempt.
     * Ambiguous or financially inconsistent events are quarantined.
     */
    public function apply(int $eventId): string
    {
        return DB::transaction(function () use ($eventId): string {
            $event = DB::table('payment_webhook_events')
                ->where('id', $eventId)
                ->lockForUpdate()
                ->first();

            if ($event === null || $event->processing_state !== WebhookProcessingState::Processing->value) {
                return 'not_claimed';
            }

            if (! $event->signature_verified) {
                return $this->review($eventId, 'signature_not_verified');
            }

            $attempt = PaymentAttempt::query()
                ->where('provider_code', $event->provider_code)
                ->where('merchant_account_ref', $event->merchant_account_ref)
                ->where('environment', $event->environment)
                ->where('provider_reference', $event->provider_reference)
                ->lockForUpdate()
                ->first();

            if (! $attempt) {
                return $this->review($eventId, 'payment_attempt_not_found');
            }

            if ((int) $attempt->amount_minor !== (int) $event->amount_minor
                || ! hash_equals((string) $attempt->currency_code, (string) $event->currency_code)) {
                return $this->review($eventId, 'payment_amount_or_currency_mismatch');
            }

            $providerStatus = PaymentStatus::tryFrom((string) $event->payment_status);
            if (! $providerStatus) {
                return $this->review($eventId, 'unsupported_provider_payment_status');
            }

            $order = Order::query()->whereKey($attempt->order_id)->lockForUpdate()->first();
            if (! $order) {
                return $this->review($eventId, 'payment_order_not_found');
            }

            if ($event->provider_occurred_at !== null && $attempt->provider_updated_at !== null) {
                $eventOccurredAt = \Illuminate\Support\Carbon::parse($event->provider_occurred_at);

                if ($eventOccurredAt->lessThan($attempt->provider_updated_at)) {
                    return $this->review($eventId, 'out_of_order_provider_event');
                }
            }

            if ($providerStatus === PaymentStatus::Succeeded) {
                if ($attempt->status === PaymentAttemptStatus::Succeeded
                    && strtolower((string) $order->payment_status) === 'paid') {
                    $this->ledger->recordSuccessfulCollection($attempt, $order, $eventId);
                    $this->affiliateCommissions->recordEligibleForOrder($order->id);
                    $this->completeEvent($eventId);

                    return 'already_settled';
                }

                if ($attempt->status === PaymentAttemptStatus::Succeeded
                    || strtolower((string) $order->payment_status) !== 'unpaid'
                    || strtolower((string) $order->status) !== 'pending'
                    || $order->payment_method !== $attempt->provider_code) {
                    return $this->review($eventId, 'order_state_not_settleable');
                }

                $attempt->forceFill([
                    'status' => PaymentAttemptStatus::Succeeded,
                    'provider_updated_at' => $event->provider_occurred_at ?? now(),
                    'completed_at' => now(),
                ])->save();

                $order->forceFill(['payment_status' => 'paid'])->save();
                $this->ledger->recordSuccessfulCollection($attempt->fresh(), $order->fresh(), $eventId);
                $this->affiliateCommissions->recordEligibleForOrder($order->id);
                $this->completeEvent($eventId);

                return 'settled';
            }

            if ($attempt->status === PaymentAttemptStatus::Succeeded) {
                return $this->review($eventId, 'conflicting_event_after_success');
            }

            $attemptStatus = match ($providerStatus) {
                PaymentStatus::Pending => PaymentAttemptStatus::Pending,
                PaymentStatus::RequiresAction => PaymentAttemptStatus::RequiresAction,
                PaymentStatus::Processing => PaymentAttemptStatus::Processing,
                PaymentStatus::Failed => PaymentAttemptStatus::Failed,
                PaymentStatus::Cancelled => PaymentAttemptStatus::Cancelled,
                PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded => null,
                PaymentStatus::Succeeded => PaymentAttemptStatus::Succeeded,
            };

            if ($attemptStatus === null) {
                return $this->review($eventId, 'refund_requires_reconciliation');
            }

            $attempt->forceFill([
                'status' => $attemptStatus,
                'provider_updated_at' => $event->provider_occurred_at ?? now(),
                'completed_at' => in_array($attemptStatus, [
                    PaymentAttemptStatus::Failed,
                    PaymentAttemptStatus::Cancelled,
                ], true) ? now() : null,
            ])->save();

            $this->completeEvent($eventId);

            return 'attempt_updated';
        }, attempts: 3);
    }

    private function review(int $eventId, string $reason): string
    {
        DB::table('payment_webhook_events')
            ->where('id', $eventId)
            ->where('processing_state', WebhookProcessingState::Processing->value)
            ->update([
                'processing_state' => WebhookProcessingState::NeedsReview->value,
                'failure_code' => $reason,
                'available_at' => null,
                'updated_at' => now(),
            ]);

        return 'needs_review';
    }

    private function completeEvent(int $eventId): void
    {
        DB::table('payment_webhook_events')
            ->where('id', $eventId)
            ->where('processing_state', WebhookProcessingState::Processing->value)
            ->update([
                'processing_state' => WebhookProcessingState::Processed->value,
                'processed_at' => now(),
                'failure_code' => null,
                'available_at' => null,
                'updated_at' => now(),
            ]);
    }
}

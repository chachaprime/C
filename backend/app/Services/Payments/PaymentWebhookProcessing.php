<?php

namespace App\Services\Payments;

use App\Data\Payments\WebhookProcessingState;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PaymentWebhookProcessing
{
    /**
     * Atomically claim a received or retryable failed event.
     * This only manages inbox work state; it never changes an order/payment.
     */
    public function claim(int $eventId): bool
    {
        return DB::transaction(function () use ($eventId): bool {
            $event = DB::table('payment_webhook_events')->where('id', $eventId)->lockForUpdate()->first();

            if ($event === null) {
                return false;
            }

            $retryable = in_array($event->processing_state, [
                WebhookProcessingState::Received->value,
                WebhookProcessingState::Failed->value,
            ], true);
            $staleClaim = $event->processing_state === WebhookProcessingState::Processing->value
                && $event->last_attempt_at !== null
                && now()->subMinutes(10)->greaterThanOrEqualTo($event->last_attempt_at);

            if (! $retryable && ! $staleClaim) {
                return false;
            }

            if ($retryable && $event->available_at !== null && now()->lt($event->available_at)) {
                return false;
            }

            if ((int) $event->processing_attempts >= 8) {
                DB::table('payment_webhook_events')->where('id', $eventId)->update([
                    'processing_state' => WebhookProcessingState::NeedsReview->value,
                    'failure_code' => 'max_processing_attempts',
                    'available_at' => null,
                    'updated_at' => now(),
                ]);

                return false;
            }

            DB::table('payment_webhook_events')->where('id', $eventId)->update([
                'processing_state' => WebhookProcessingState::Processing->value,
                'processing_attempts' => ((int) $event->processing_attempts) + 1,
                'last_attempt_at' => now(),
                'available_at' => null,
                'updated_at' => now(),
            ]);

            return true;
        }, attempts: 3);
    }

    public function complete(int $eventId): bool
    {
        return DB::table('payment_webhook_events')
            ->where('id', $eventId)
            ->where('processing_state', WebhookProcessingState::Processing->value)
            ->update([
                'processing_state' => WebhookProcessingState::Processed->value,
                'processed_at' => now(),
                'failure_code' => null,
                'available_at' => null,
                'updated_at' => now(),
            ]) === 1;
    }

    public function fail(int $eventId, string $failureCode, int $retryAfterSeconds = 0): bool
    {
        if (! preg_match('/^[a-z0-9_]{2,80}$/', $failureCode)) {
            throw new RuntimeException('Webhook failure code is invalid.');
        }

        if ($retryAfterSeconds < 0 || $retryAfterSeconds > 604800) {
            throw new RuntimeException('Webhook retry delay must be between zero and seven days.');
        }

        return DB::table('payment_webhook_events')
            ->where('id', $eventId)
            ->where('processing_state', WebhookProcessingState::Processing->value)
            ->update([
                'processing_state' => WebhookProcessingState::Failed->value,
                'failure_code' => $failureCode,
                'available_at' => $retryAfterSeconds > 0 ? now()->addSeconds($retryAfterSeconds) : now(),
                'updated_at' => now(),
            ]) === 1;
    }

    public function requireReview(int $eventId, string $reasonCode): bool
    {
        if (! preg_match('/^[a-z0-9_]{2,80}$/', $reasonCode)) {
            throw new RuntimeException('Webhook review reason code is invalid.');
        }

        return DB::table('payment_webhook_events')
            ->where('id', $eventId)
            ->where('processing_state', WebhookProcessingState::Processing->value)
            ->update([
                'processing_state' => WebhookProcessingState::NeedsReview->value,
                'failure_code' => $reasonCode,
                'available_at' => null,
                'updated_at' => now(),
            ]) === 1;
    }
}

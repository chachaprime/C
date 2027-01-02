<?php

namespace App\Services\Payments;

use App\Data\Payments\VerifiedPaymentEvent;
use App\Data\Payments\WebhookEventDisposition;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PaymentWebhookInbox
{
    /**
     * Persist only provider-authenticated events. Raw webhook bodies and
     * credentials are intentionally not retained in this inbox.
     */
    public function recordVerifiedEvent(
        string $providerCode,
        string $merchantAccountReference,
        string $environment,
        VerifiedPaymentEvent $event,
    ): WebhookEventDisposition {
        if (! preg_match('/^[a-z0-9_-]{2,64}$/', $providerCode)
            || $merchantAccountReference === ''
            || strlen($merchantAccountReference) > 128
            || ! in_array($environment, ['sandbox', 'live'], true)) {
            throw new RuntimeException('Webhook provider account identity is invalid.');
        }

        return DB::transaction(function () use ($providerCode, $merchantAccountReference, $environment, $event): WebhookEventDisposition {
            $now = now();

            $inserted = DB::table('payment_webhook_events')->insertOrIgnore([
                'provider_code' => $providerCode,
                'merchant_account_ref' => $merchantAccountReference,
                'environment' => $environment,
                'provider_event_id' => $event->providerEventId,
                'event_type' => $event->eventType,
                'provider_reference' => $event->providerReference,
                'payload_sha256' => $event->payloadSha256,
                'payment_status' => $event->status->value,
                'amount_minor' => $event->amountMinor,
                'currency_code' => $event->currencyCode,
                'signature_verified' => true,
                'processing_state' => 'received',
                'provider_occurred_at' => $event->occurredAt,
                'received_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $record = DB::table('payment_webhook_events')
                ->where('provider_code', $providerCode)
                ->where('merchant_account_ref', $merchantAccountReference)
                ->where('environment', $environment)
                ->where('provider_event_id', $event->providerEventId)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                throw new RuntimeException('Webhook inbox could not persist or retrieve the event.');
            }

            if ($inserted === 1) {
                return WebhookEventDisposition::New;
            }

            if ($record->processing_state === 'conflict') {
                return WebhookEventDisposition::Conflict;
            }

            if (hash_equals((string) $record->payload_sha256, $event->payloadSha256)) {
                return WebhookEventDisposition::Duplicate;
            }

            DB::table('payment_webhook_events')
                ->where('id', $record->id)
                ->update([
                    'processing_state' => 'conflict',
                    'failure_code' => 'event_payload_conflict',
                    'updated_at' => $now,
                ]);

            return WebhookEventDisposition::Conflict;
        }, attempts: 3);
    }
}

<?php

namespace App\Services\Payments;

use App\Models\SellerPayoutRequest;
use Illuminate\Support\Facades\DB;

final class SellerPayoutWebhookProcessing
{
    public function __construct(private readonly SellerPayoutAdministrationService $payouts)
    {
    }

    /**
     * Claim and apply one authenticated payout event. Mismatches are quarantined
     * for human review and never cause a wallet or ledger mutation.
     */
    public function process(int $eventId): string
    {
        $claimed = DB::transaction(function () use ($eventId): bool {
            $event = DB::table('seller_payout_webhook_events')->where('id', $eventId)->lockForUpdate()->first();
            if ($event === null || ! (bool) $event->signature_verified) {
                return false;
            }

            if ($event->processing_state === 'processed') {
                return false;
            }

            $retryable = in_array($event->processing_state, ['received', 'failed'], true);
            $stale = $event->processing_state === 'processing'
                && $event->last_attempt_at !== null
                && now()->subMinutes(10)->greaterThanOrEqualTo($event->last_attempt_at);

            if (! $retryable && ! $stale) {
                return false;
            }

            if ((int) $event->processing_attempts >= 8) {
                DB::table('seller_payout_webhook_events')->where('id', $eventId)->update([
                    'processing_state' => 'needs_review',
                    'processing_failure_code' => 'max_processing_attempts',
                    'updated_at' => now(),
                ]);
                return false;
            }

            DB::table('seller_payout_webhook_events')->where('id', $eventId)->update([
                'processing_state' => 'processing',
                'processing_attempts' => ((int) $event->processing_attempts) + 1,
                'last_attempt_at' => now(),
                'processing_failure_code' => null,
                'updated_at' => now(),
            ]);

            return true;
        }, attempts: 3);

        if (! $claimed) {
            $state = DB::table('seller_payout_webhook_events')->where('id', $eventId)->value('processing_state');
            return $state === 'processed' ? 'processed' : ($state ?? 'missing');
        }

        return DB::transaction(function () use ($eventId): string {
            $event = DB::table('seller_payout_webhook_events')->where('id', $eventId)->lockForUpdate()->first();
            if ($event === null || $event->processing_state !== 'processing' || ! (bool) $event->signature_verified) {
                return 'not_claimed';
            }

            $payout = SellerPayoutRequest::query()
                ->where('payout_number', $event->payout_number)
                ->lockForUpdate()
                ->first();

            $mismatch = $payout === null
                || $payout->status !== 'processing'
                || $payout->provider_code !== $event->provider_code
                || $payout->merchant_account_ref !== $event->merchant_account_ref
                || $payout->provider_environment !== $event->environment
                || $payout->provider_reference === null
                || ! hash_equals((string) $payout->provider_reference, (string) $event->provider_reference)
                || (int) $payout->amount_minor !== (int) $event->amount_minor
                || ! hash_equals((string) $payout->currency_code, (string) $event->currency_code);

            if ($mismatch) {
                DB::table('seller_payout_webhook_events')->where('id', $eventId)->update([
                    'processing_state' => 'needs_review',
                    'processing_failure_code' => 'payout_context_mismatch',
                    'updated_at' => now(),
                ]);
                return 'needs_review';
            }

            $this->payouts->recordVerifiedOutcome(
                $payout->id,
                (bool) $event->payout_succeeded,
                (string) $event->provider_reference,
                $event->failure_code,
                [
                    'provider_code' => $event->provider_code,
                    'merchant_account_ref' => $event->merchant_account_ref,
                    'environment' => $event->environment,
                    'provider_event_id' => $event->provider_event_id,
                    'payload_sha256' => $event->payload_sha256,
                    'signature_verified' => true,
                ],
            );

            DB::table('seller_payout_webhook_events')->where('id', $eventId)->update([
                'processing_state' => 'processed',
                'processed_at' => now(),
                'processing_failure_code' => null,
                'updated_at' => now(),
            ]);

            return 'processed';
        }, attempts: 3);
    }
}

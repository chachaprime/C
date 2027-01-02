<?php

namespace Tests\Feature\Payments;

use App\Services\Payments\SellerPayoutWebhookProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProcessSellerPayoutWebhooksCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_processes_only_retryable_and_stale_events_with_a_bounded_limit(): void
    {
        $now = now();
        $base = [
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'merchant-1',
            'environment' => 'sandbox',
            'provider_event_id' => 'event-',
            'event_type' => 'payout.succeeded',
            'payout_number' => 'CH-WD-1',
            'provider_reference' => 'provider-ref-1',
            'payout_succeeded' => true,
            'amount_minor' => 1000,
            'currency_code' => 'PKR',
            'payload_sha256' => str_repeat('a', 64),
            'signature_verified' => true,
            'received_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $ids = [];
        foreach (['received', 'failed', 'processing', 'processed', 'needs_review'] as $index => $state) {
            $ids[$state] = DB::table('seller_payout_webhook_events')->insertGetId(array_merge($base, [
                'provider_event_id' => 'event-'.$index,
                'processing_state' => $state,
                'last_attempt_at' => $state === 'processing' ? now()->subMinutes(11) : null,
            ]));
        }

        $this->artisan('chacha:payout-webhooks:process --limit=10')
            ->expectsOutput('Inspected 3 payout webhook event(s).')
            ->expectsOutput('needs_review: 3')
            ->assertSuccessful();

        $this->artisan('chacha:payout-webhooks:process --limit=501')
            ->expectsOutput('The limit must be between 1 and 500.')
            ->assertExitCode(2);
    }
}

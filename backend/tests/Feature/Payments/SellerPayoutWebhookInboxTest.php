<?php

namespace Tests\Feature\Payments;

use App\Contracts\Payments\PayoutGateway;
use App\Data\Payments\VerifiedPayoutEvent;
use App\Data\Payments\WebhookEventDisposition;
use App\Services\Payments\SellerPayoutWebhookInbox;
use App\Services\Payments\SellerPayoutWebhookReceiver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SellerPayoutWebhookInboxTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $hash = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): VerifiedPayoutEvent
    {
        return new VerifiedPayoutEvent(
            providerEventId: 'payout-event-1001',
            eventType: 'payout.succeeded',
            payoutNumber: 'CH-WD-1001',
            providerReference: 'provider-payout-1001',
            succeeded: true,
            amountMinor: 250000,
            currencyCode: 'PKR',
            payloadSha256: $hash,
        );
    }

    #[Test]
    public function it_records_only_verified_payout_event_metadata_and_deduplicates_replays(): void
    {
        $inbox = app(SellerPayoutWebhookInbox::class);
        $this->assertSame(WebhookEventDisposition::New, $inbox->recordVerifiedEvent('payfast_pk', 'merchant-1', 'sandbox', $this->event()));
        $this->assertSame(WebhookEventDisposition::Duplicate, $inbox->recordVerifiedEvent('payfast_pk', 'merchant-1', 'sandbox', $this->event()));

        $this->assertDatabaseCount('seller_payout_webhook_events', 1);
        $record = (array) DB::table('seller_payout_webhook_events')->first();
        $this->assertSame(1, (int) $record['signature_verified']);
        $this->assertSame('received', $record['processing_state']);
        $this->assertArrayNotHasKey('raw_payload', $record);
    }

    #[Test]
    public function it_quarantines_same_event_identity_with_a_different_payload(): void
    {
        $inbox = app(SellerPayoutWebhookInbox::class);
        $inbox->recordVerifiedEvent('payfast_pk', 'merchant-1', 'sandbox', $this->event());
        $result = $inbox->recordVerifiedEvent('payfast_pk', 'merchant-1', 'sandbox', $this->event(str_repeat('b', 64)));

        $this->assertSame(WebhookEventDisposition::Conflict, $result);
        $this->assertDatabaseHas('seller_payout_webhook_events', [
            'provider_event_id' => 'payout-event-1001',
            'processing_state' => 'conflict',
            'processing_failure_code' => 'event_payload_conflict',
        ]);
    }

    #[Test]
    public function event_identity_is_scoped_to_provider_account_and_environment(): void
    {
        $inbox = app(SellerPayoutWebhookInbox::class);
        $inbox->recordVerifiedEvent('payfast_pk', 'merchant-1', 'sandbox', $this->event());
        $inbox->recordVerifiedEvent('payfast_pk', 'merchant-2', 'sandbox', $this->event());
        $inbox->recordVerifiedEvent('payfast_pk', 'merchant-1', 'live', $this->event());

        $this->assertDatabaseCount('seller_payout_webhook_events', 3);
    }

    #[Test]
    public function receiver_rejects_unverified_payload_fingerprint_before_inbox_insert(): void
    {
        $gateway = new class implements PayoutGateway {
            public function providerCode(): string { return 'payfast_pk'; }
            public function verifyPayoutWebhook(string $rawBody, array $headers): VerifiedPayoutEvent
            {
                return new VerifiedPayoutEvent(
                    'event-1', 'payout.succeeded', 'CH-WD-1', 'provider-ref-1',
                    true, 1000, 'PKR', str_repeat('0', 64)
                );
            }
        };

        $this->expectException(InvalidArgumentException::class);
        app(SellerPayoutWebhookReceiver::class)->receive($gateway, 'merchant-1', 'sandbox', '{"event":"x"}', []);
    }

    #[Test]
    public function receiver_accepts_only_adapter_authenticated_event_with_exact_body_hash(): void
    {
        $body = '{"event":"payout.succeeded"}';
        $gateway = new class($body) implements PayoutGateway {
            public function __construct(private string $body) {}
            public function providerCode(): string { return 'payfast_pk'; }
            public function verifyPayoutWebhook(string $rawBody, array $headers): VerifiedPayoutEvent
            {
                if (! hash_equals($this->body, $rawBody)) {
                    throw new InvalidArgumentException('Signature verification failed.');
                }
                return new VerifiedPayoutEvent(
                    'event-2', 'payout.succeeded', 'CH-WD-2', 'provider-ref-2',
                    true, 1000, 'PKR', hash('sha256', $rawBody)
                );
            }
        };

        $result = app(SellerPayoutWebhookReceiver::class)->receive($gateway, 'merchant-1', 'sandbox', $body, []);
        $this->assertSame(WebhookEventDisposition::New, $result);
        $this->assertDatabaseHas('seller_payout_webhook_events', ['provider_event_id' => 'event-2', 'signature_verified' => 1]);
    }
}

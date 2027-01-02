<?php

namespace Tests\Feature\Payments;

use App\Data\Payments\PaymentStatus;
use App\Data\Payments\VerifiedPaymentEvent;
use App\Data\Payments\WebhookEventDisposition;
use App\Services\Payments\PaymentWebhookInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentWebhookInboxTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $hash = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): VerifiedPaymentEvent
    {
        return new VerifiedPaymentEvent(
            providerEventId: 'event-1001',
            eventType: 'payment.succeeded',
            providerReference: 'provider-txn-1001',
            status: PaymentStatus::Succeeded,
            amountMinor: 125050,
            currencyCode: 'PKR',
            payloadSha256: $hash,
        );
    }

    #[Test]
    public function it_records_a_new_authenticated_event_without_storing_raw_payload(): void
    {
        $result = app(PaymentWebhookInbox::class)->recordVerifiedEvent('payfast_pk', 'merchant-account-1', 'sandbox', $this->event());

        $this->assertSame(WebhookEventDisposition::New, $result);
        $this->assertDatabaseHas('payment_webhook_events', [
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'merchant-account-1',
            'environment' => 'sandbox',
            'provider_event_id' => 'event-1001',
            'signature_verified' => 1,
            'processing_state' => 'received',
            'payload_sha256' => str_repeat('a', 64),
        ]);
        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->assertArrayNotHasKey('raw_payload', (array) DB::table('payment_webhook_events')->first());
    }

    #[Test]
    public function it_treats_the_same_event_and_payload_as_a_duplicate(): void
    {
        $inbox = app(PaymentWebhookInbox::class);

        $this->assertSame(WebhookEventDisposition::New, $inbox->recordVerifiedEvent('payfast_pk', 'merchant-account-1', 'sandbox', $this->event()));
        $this->assertSame(WebhookEventDisposition::Duplicate, $inbox->recordVerifiedEvent('payfast_pk', 'merchant-account-1', 'sandbox', $this->event()));
        $this->assertDatabaseCount('payment_webhook_events', 1);
    }

    #[Test]
    public function it_marks_same_event_identity_with_a_different_payload_as_conflict(): void
    {
        $inbox = app(PaymentWebhookInbox::class);

        $inbox->recordVerifiedEvent('payfast_pk', 'merchant-account-1', 'sandbox', $this->event());
        $result = $inbox->recordVerifiedEvent('payfast_pk', 'merchant-account-1', 'sandbox', $this->event(str_repeat('b', 64)));

        $this->assertSame(WebhookEventDisposition::Conflict, $result);
        $this->assertDatabaseHas('payment_webhook_events', [
            'provider_event_id' => 'event-1001',
            'processing_state' => 'conflict',
            'failure_code' => 'event_payload_conflict',
        ]);
        $this->assertDatabaseCount('payment_webhook_events', 1);
    }

    #[Test]
    public function event_identity_is_scoped_to_provider_and_merchant_account(): void
    {
        $inbox = app(PaymentWebhookInbox::class);

        $this->assertSame(WebhookEventDisposition::New, $inbox->recordVerifiedEvent('payfast_pk', 'merchant-account-1', 'sandbox', $this->event()));
        $this->assertSame(WebhookEventDisposition::New, $inbox->recordVerifiedEvent('payfast_pk', 'merchant-account-2', 'sandbox', $this->event()));
        $this->assertSame(WebhookEventDisposition::New, $inbox->recordVerifiedEvent('another_provider', 'merchant-account-1', 'sandbox', $this->event()));
        $this->assertSame(WebhookEventDisposition::New, $inbox->recordVerifiedEvent('payfast_pk', 'merchant-account-1', 'live', $this->event()));
        $this->assertDatabaseCount('payment_webhook_events', 4);
    }

    #[Test]
    public function it_rejects_invalid_provider_or_merchant_identity(): void
    {
        $this->expectException(\RuntimeException::class);

        app(PaymentWebhookInbox::class)->recordVerifiedEvent('../provider', 'merchant-account-1', 'sandbox', $this->event());
    }
}

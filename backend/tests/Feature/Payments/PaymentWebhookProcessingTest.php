<?php

namespace Tests\Feature\Payments;

use App\Data\Payments\PaymentStatus;
use App\Data\Payments\VerifiedPaymentEvent;
use App\Services\Payments\PaymentWebhookInbox;
use App\Services\Payments\PaymentWebhookProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentWebhookProcessingTest extends TestCase
{
    use RefreshDatabase;

    private function createEvent(): int
    {
        app(PaymentWebhookInbox::class)->recordVerifiedEvent(
            'payfast_pk',
            'merchant-account-1',
            'sandbox',
            new VerifiedPaymentEvent(
                providerEventId: 'event-process-1',
                eventType: 'payment.succeeded',
                providerReference: 'provider-txn-process-1',
                status: PaymentStatus::Succeeded,
                amountMinor: 10000,
                currencyCode: 'PKR',
                payloadSha256: str_repeat('c', 64),
            ),
        );

        return (int) DB::table('payment_webhook_events')->value('id');
    }

    #[Test]
    public function it_claims_an_event_once_and_completes_only_claimed_work(): void
    {
        $id = $this->createEvent();
        $processor = app(PaymentWebhookProcessing::class);

        $this->assertTrue($processor->claim($id));
        $this->assertFalse($processor->claim($id));
        $this->assertFalse($processor->complete($id - 100));
        $this->assertTrue($processor->complete($id));
        $this->assertFalse($processor->complete($id));

        $this->assertDatabaseHas('payment_webhook_events', [
            'id' => $id,
            'processing_state' => 'processed',
            'processing_attempts' => 1,
        ]);
    }

    #[Test]
    public function it_recovers_a_processing_claim_after_the_worker_lease_expires(): void
    {
        $id = $this->createEvent();
        $processor = app(PaymentWebhookProcessing::class);

        $this->assertTrue($processor->claim($id));
        $this->assertFalse($processor->claim($id));

        $this->travel(601)->seconds();
        $this->assertTrue($processor->claim($id));

        $this->assertDatabaseHas('payment_webhook_events', [
            'id' => $id,
            'processing_state' => 'processing',
            'processing_attempts' => 2,
        ]);
    }

    #[Test]
    public function it_moves_events_to_manual_review_after_eight_processing_attempts(): void
    {
        $id = $this->createEvent();
        DB::table('payment_webhook_events')->where('id', $id)->update([
            'processing_state' => 'failed',
            'processing_attempts' => 8,
            'available_at' => now(),
        ]);

        $this->assertFalse(app(PaymentWebhookProcessing::class)->claim($id));

        $this->assertDatabaseHas('payment_webhook_events', [
            'id' => $id,
            'processing_state' => 'needs_review',
            'processing_attempts' => 8,
            'failure_code' => 'max_processing_attempts',
        ]);
    }

    #[Test]
    public function it_retries_failed_events_only_after_the_backoff_window(): void
    {
        $id = $this->createEvent();
        $processor = app(PaymentWebhookProcessing::class);

        $this->assertTrue($processor->claim($id));
        $this->assertTrue($processor->fail($id, 'provider_timeout', 120));
        $this->assertFalse($processor->claim($id));

        $this->travel(121)->seconds();
        $this->assertTrue($processor->claim($id));

        $this->assertDatabaseHas('payment_webhook_events', [
            'id' => $id,
            'processing_state' => 'processing',
            'processing_attempts' => 2,
        ]);
    }

    #[Test]
    public function it_can_quarantine_a_claimed_event_for_manual_review(): void
    {
        $id = $this->createEvent();
        $processor = app(PaymentWebhookProcessing::class);

        $this->assertTrue($processor->claim($id));
        $this->assertTrue($processor->requireReview($id, 'amount_mismatch'));
        $this->assertFalse($processor->claim($id));

        $this->assertDatabaseHas('payment_webhook_events', [
            'id' => $id,
            'processing_state' => 'needs_review',
            'failure_code' => 'amount_mismatch',
        ]);
    }

    #[Test]
    public function it_rejects_unbounded_retry_delays_and_invalid_failure_codes(): void
    {
        $id = $this->createEvent();
        $processor = app(PaymentWebhookProcessing::class);
        $this->assertTrue($processor->claim($id));

        $this->expectException(\RuntimeException::class);
        $processor->fail($id, 'bad code', 9999999);
    }
}

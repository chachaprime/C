<?php

namespace Tests\Feature\Payments;

use App\Data\Payments\PaymentAttemptStatus;
use App\Data\Payments\PaymentStatus;
use App\Data\Payments\VerifiedPaymentEvent;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Payments\PaymentWebhookInbox;
use App\Services\Payments\PaymentWebhookProcessing;
use App\Services\Payments\VerifiedPaymentEventApplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VerifiedPaymentEventApplierTest extends TestCase
{
    use RefreshDatabase;

    protected function paymentContext(string $total = '550.00'): array
    {
        $user = User::factory()->create();
        $order = $user->orders()->create([
            'order_number' => 'CH-WEBHOOK-'.strtoupper(uniqid()),
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'payfast_pk',
            'currency_code' => 'PKR',
            'subtotal' => $total,
            'shipping_total' => '0.00',
            'tax_total' => '0.00',
            'grand_total' => $total,
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
        $attempt = PaymentAttempt::query()->create([
            'order_id' => $order->id,
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'merchant-main',
            'environment' => 'sandbox',
            'idempotency_key' => 'webhook-test-'.strtolower(uniqid()),
            'provider_reference' => 'provider-txn-'.strtolower(uniqid()),
            'amount_minor' => (int) round((float) $total * 100),
            'currency_code' => 'PKR',
            'status' => PaymentAttemptStatus::Pending,
        ]);

        return [$order, $attempt];
    }

    protected function claimedEvent(
        PaymentAttempt $attempt,
        PaymentStatus $status = PaymentStatus::Succeeded,
        ?int $amount = null,
        string $currency = 'PKR',
        ?string $occurredAt = null,
    ): int {
        app(PaymentWebhookInbox::class)->recordVerifiedEvent(
            'payfast_pk',
            'merchant-main',
            'sandbox',
            new VerifiedPaymentEvent(
                providerEventId: 'evt-'.strtolower(uniqid()),
                eventType: 'payment.'.str_replace('_', '.', $status->value),
                providerReference: (string) $attempt->provider_reference,
                status: $status,
                amountMinor: $amount ?? $attempt->amount_minor,
                currencyCode: $currency,
                payloadSha256: hash('sha256', uniqid('', true)),
                occurredAt: $occurredAt,
            ),
        );

        $id = (int) DB::table('payment_webhook_events')->latest('id')->value('id');
        $this->assertTrue(app(PaymentWebhookProcessing::class)->claim($id));

        return $id;
    }

    #[Test]
    public function it_marks_order_paid_only_after_a_claimed_verified_event_matches_the_attempt(): void
    {
        [$order, $attempt] = $this->paymentContext();
        $eventId = $this->claimedEvent($attempt);

        $result = app(VerifiedPaymentEventApplier::class)->apply($eventId);

        $this->assertSame('settled', $result);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(PaymentAttemptStatus::Succeeded, $attempt->fresh()->status);
        $this->assertNotNull($attempt->fresh()->completed_at);
        $this->assertDatabaseHas('payment_webhook_events', [
            'id' => $eventId,
            'processing_state' => 'processed',
            'failure_code' => null,
        ]);
    }

    #[Test]
    public function it_matches_the_exact_environment_when_provider_references_overlap(): void
    {
        [$order, $sandboxAttempt] = $this->paymentContext();
        $liveAttempt = PaymentAttempt::query()->create([
            'order_id' => $order->id,
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'merchant-main',
            'environment' => 'live',
            'idempotency_key' => 'live-webhook-test-'.strtolower(uniqid()),
            'provider_reference' => $sandboxAttempt->provider_reference,
            'amount_minor' => $sandboxAttempt->amount_minor,
            'currency_code' => 'PKR',
            'status' => PaymentAttemptStatus::Pending,
        ]);
        $eventId = $this->claimedEvent($sandboxAttempt);

        $result = app(VerifiedPaymentEventApplier::class)->apply($eventId);

        $this->assertSame('settled', $result);
        $this->assertSame(PaymentAttemptStatus::Succeeded, $sandboxAttempt->fresh()->status);
        $this->assertSame(PaymentAttemptStatus::Pending, $liveAttempt->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    #[Test]
    public function it_quarantines_amount_mismatches_without_marking_the_order_paid(): void
    {
        [$order, $attempt] = $this->paymentContext();
        $eventId = $this->claimedEvent($attempt, amount: $attempt->amount_minor + 1);

        $result = app(VerifiedPaymentEventApplier::class)->apply($eventId);

        $this->assertSame('needs_review', $result);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertSame(PaymentAttemptStatus::Pending, $attempt->fresh()->status);
        $this->assertDatabaseHas('payment_webhook_events', [
            'id' => $eventId,
            'processing_state' => 'needs_review',
            'failure_code' => 'payment_amount_or_currency_mismatch',
        ]);
    }

    #[Test]
    public function it_quarantines_provider_events_older_than_the_attempts_last_update(): void
    {
        [$order, $attempt] = $this->paymentContext();
        $attempt->update(['provider_updated_at' => now()]);
        $eventId = $this->claimedEvent($attempt, PaymentStatus::Failed, occurredAt: now()->subMinutes(2)->toISOString());

        $result = app(VerifiedPaymentEventApplier::class)->apply($eventId);

        $this->assertSame('needs_review', $result);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertSame(PaymentAttemptStatus::Pending, $attempt->fresh()->status);
        $this->assertDatabaseHas('payment_webhook_events', [
            'id' => $eventId,
            'processing_state' => 'needs_review',
            'failure_code' => 'out_of_order_provider_event',
        ]);
    }

    #[Test]
    public function it_records_a_verified_failure_without_marking_the_order_paid(): void
    {
        [$order, $attempt] = $this->paymentContext();
        $eventId = $this->claimedEvent($attempt, PaymentStatus::Failed);

        $result = app(VerifiedPaymentEventApplier::class)->apply($eventId);

        $this->assertSame('attempt_updated', $result);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertSame(PaymentAttemptStatus::Failed, $attempt->fresh()->status);
    }

    #[Test]
    public function it_does_not_settle_an_order_that_is_already_cancelled(): void
    {
        [$order, $attempt] = $this->paymentContext();
        $order->update(['status' => 'cancelled']);
        $eventId = $this->claimedEvent($attempt);

        $result = app(VerifiedPaymentEventApplier::class)->apply($eventId);

        $this->assertSame('needs_review', $result);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertSame(PaymentAttemptStatus::Pending, $attempt->fresh()->status);
    }

    #[Test]
    public function it_will_not_apply_an_event_that_has_not_been_claimed(): void
    {
        [$order, $attempt] = $this->paymentContext();
        app(PaymentWebhookInbox::class)->recordVerifiedEvent(
            'payfast_pk',
            'merchant-main',
            'sandbox',
            new VerifiedPaymentEvent(
                providerEventId: 'evt-unclaimed',
                eventType: 'payment.succeeded',
                providerReference: (string) $attempt->provider_reference,
                status: PaymentStatus::Succeeded,
                amountMinor: $attempt->amount_minor,
                currencyCode: 'PKR',
                payloadSha256: str_repeat('d', 64),
            ),
        );
        $eventId = (int) DB::table('payment_webhook_events')->latest('id')->value('id');

        $this->assertSame('not_claimed', app(VerifiedPaymentEventApplier::class)->apply($eventId));
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }
}

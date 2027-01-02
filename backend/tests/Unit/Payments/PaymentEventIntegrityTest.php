<?php

namespace Tests\Unit\Payments;

use App\Data\Payments\PaymentStatus;
use App\Data\Payments\VerifiedPaymentEvent;
use App\Data\Payments\WebhookEventDisposition;
use App\Services\Payments\PaymentEventMatcher;
use App\Services\Payments\WebhookEventFingerprint;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentEventIntegrityTest extends TestCase
{
    private function event(
        string $reference = 'provider-txn-123',
        int $amount = 125050,
        string $currency = 'PKR',
        string $hash = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ): VerifiedPaymentEvent {
        return new VerifiedPaymentEvent(
            providerEventId: 'evt-123',
            eventType: 'payment.succeeded',
            providerReference: $reference,
            status: PaymentStatus::Succeeded,
            amountMinor: $amount,
            currencyCode: $currency,
            payloadSha256: $hash,
        );
    }

    #[Test]
    public function it_accepts_an_event_only_when_reference_amount_and_currency_match(): void
    {
        app(PaymentEventMatcher::class)->assertMatches($this->event(), 'provider-txn-123', 125050, 'PKR');

        $this->assertTrue(true);
    }

    #[Test]
    public function it_rejects_a_different_provider_transaction_reference(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reference does not match');

        app(PaymentEventMatcher::class)->assertMatches($this->event(), 'another-transaction', 125050, 'PKR');
    }

    #[Test]
    public function it_rejects_an_amount_mismatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('amount does not match');

        app(PaymentEventMatcher::class)->assertMatches($this->event(), 'provider-txn-123', 125049, 'PKR');
    }

    #[Test]
    public function it_rejects_a_currency_mismatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('currency does not match');

        app(PaymentEventMatcher::class)->assertMatches($this->event(), 'provider-txn-123', 125050, 'CNY');
    }

    #[Test]
    public function it_rejects_invalid_expected_payment_context(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected payment context is invalid');

        app(PaymentEventMatcher::class)->assertMatches($this->event(), 'provider-txn-123', 0, 'PKR');
    }

    #[Test]
    public function it_classifies_first_seen_event_as_new(): void
    {
        $this->assertSame(
            WebhookEventDisposition::New,
            app(WebhookEventFingerprint::class)->compare(null, str_repeat('a', 64)),
        );
    }

    #[Test]
    public function it_classifies_same_event_payload_as_duplicate(): void
    {
        $hash = str_repeat('b', 64);

        $this->assertSame(
            WebhookEventDisposition::Duplicate,
            app(WebhookEventFingerprint::class)->compare($hash, $hash),
        );
    }

    #[Test]
    public function it_classifies_same_event_id_with_different_payload_as_conflict(): void
    {
        $this->assertSame(
            WebhookEventDisposition::Conflict,
            app(WebhookEventFingerprint::class)->compare(str_repeat('a', 64), str_repeat('b', 64)),
        );
    }

    #[Test]
    public function it_rejects_malformed_payload_fingerprints(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(WebhookEventFingerprint::class)->compare(null, 'not-a-sha256-hash');
    }
}

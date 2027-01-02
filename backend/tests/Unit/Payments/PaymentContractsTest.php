<?php

namespace Tests\Unit\Payments;

use App\Data\Payments\PaymentCheckoutRequest;
use App\Data\Payments\PaymentStatus;
use App\Data\Payments\VerifiedPaymentEvent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentContractsTest extends TestCase
{
    #[Test]
    public function checkout_request_accepts_a_server_calculated_minor_unit_amount(): void
    {
        $request = new PaymentCheckoutRequest(
            orderNumber: 'CH-20261229-ABCD1234',
            amountMinor: 125050,
            currencyCode: 'PKR',
            idempotencyKey: 'order-123-attempt-1',
        );

        $this->assertSame(125050, $request->amountMinor);
        $this->assertSame('PKR', $request->currencyCode);
    }

    #[Test]
    public function checkout_request_rejects_non_positive_amounts(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PaymentCheckoutRequest(
            orderNumber: 'CH-TEST',
            amountMinor: 0,
            currencyCode: 'PKR',
            idempotencyKey: 'checkout-test',
        );
    }

    #[Test]
    public function checkout_request_rejects_invalid_currency_codes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PaymentCheckoutRequest(
            orderNumber: 'CH-TEST',
            amountMinor: 100,
            currencyCode: 'pkr',
            idempotencyKey: 'checkout-test',
        );
    }

    #[Test]
    public function verified_events_require_a_sha256_payload_fingerprint(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new VerifiedPaymentEvent(
            providerEventId: 'evt-test',
            eventType: 'payment.succeeded',
            providerReference: 'txn-test',
            status: PaymentStatus::Succeeded,
            amountMinor: 1000,
            currencyCode: 'CNY',
            payloadSha256: 'not-a-hash',
        );
    }

    #[Test]
    public function payment_statuses_are_normalized_without_provider_specific_values(): void
    {
        $this->assertSame('succeeded', PaymentStatus::Succeeded->value);
        $this->assertSame('partially_refunded', PaymentStatus::PartiallyRefunded->value);
    }
}

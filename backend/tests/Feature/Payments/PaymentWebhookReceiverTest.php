<?php

namespace Tests\Feature\Payments;

use App\Contracts\Payments\PaymentGateway;
use App\Data\Payments\PaymentStatus;
use App\Data\Payments\VerifiedPaymentEvent;
use App\Data\Payments\WebhookEventDisposition;
use App\Services\Payments\PaymentWebhookReceiver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentWebhookReceiverTest extends TestCase
{
    use RefreshDatabase;

    private function gatewayFor(string $rawBody): PaymentGateway
    {
        $gateway = $this->createMock(PaymentGateway::class);
        $gateway->method('providerCode')->willReturn('test_provider');
        $gateway->expects($this->once())
            ->method('verifyWebhook')
            ->with($rawBody, ['X-Test-Signature' => 'verified-by-test-adapter'])
            ->willReturn(new VerifiedPaymentEvent(
                providerEventId: 'evt-receiver-1',
                eventType: 'payment.succeeded',
                providerReference: 'txn-receiver-1',
                status: PaymentStatus::Succeeded,
                amountMinor: 5000,
                currencyCode: 'PKR',
                payloadSha256: hash('sha256', $rawBody),
            ));

        return $gateway;
    }

    #[Test]
    public function it_verifies_the_exact_raw_body_and_records_the_event_under_the_adapter_provider(): void
    {
        $rawBody = '{"id":"evt-receiver-1","status":"success"}';
        $gateway = $this->gatewayFor($rawBody);

        $result = app(PaymentWebhookReceiver::class)->receive(
            $gateway,
            'merchant-account-test',
            'sandbox',
            $rawBody,
            ['X-Test-Signature' => 'verified-by-test-adapter'],
        );

        $this->assertSame(WebhookEventDisposition::New, $result);
        $this->assertDatabaseHas('payment_webhook_events', [
            'provider_code' => 'test_provider',
            'merchant_account_ref' => 'merchant-account-test',
            'environment' => 'sandbox',
            'provider_event_id' => 'evt-receiver-1',
            'payload_sha256' => hash('sha256', $rawBody),
            'signature_verified' => 1,
        ]);
    }

    #[Test]
    public function it_rejects_an_event_fingerprint_that_does_not_match_the_raw_body(): void
    {
        $rawBody = '{"id":"evt-receiver-1","status":"success"}';
        $gateway = $this->createMock(PaymentGateway::class);
        $gateway->method('providerCode')->willReturn('test_provider');
        $gateway->expects($this->once())
            ->method('verifyWebhook')
            ->with($rawBody, [])
            ->willReturn(new VerifiedPaymentEvent(
                providerEventId: 'evt-receiver-1',
                eventType: 'payment.succeeded',
                providerReference: 'txn-receiver-1',
                status: PaymentStatus::Succeeded,
                amountMinor: 5000,
                currencyCode: 'PKR',
                payloadSha256: str_repeat('a', 64),
            ));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fingerprint does not match');

        app(PaymentWebhookReceiver::class)->receive($gateway, 'merchant-account-test', 'sandbox', $rawBody, []);
    }

    #[Test]
    public function it_rejects_an_empty_raw_body_before_calling_the_adapter(): void
    {
        $gateway = $this->createMock(PaymentGateway::class);
        $gateway->expects($this->never())->method('verifyWebhook');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be empty');

        app(PaymentWebhookReceiver::class)->receive($gateway, 'merchant-account-test', 'sandbox', '', []);
    }
}

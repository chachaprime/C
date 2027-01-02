<?php

namespace Tests\Unit\Payments;

use App\Data\Payments\PaymentCheckoutRequest;
use App\Services\Payments\PayFastPakistanHostedCheckout;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class PayFastPakistanHostedCheckoutTest extends TestCase
{
    protected function configureSandbox(): void
    {
        config()->set('payfast', [
            'enabled' => true,
            'mode' => 'sandbox',
            'merchant_id' => 'sandbox-merchant',
            'secured_key' => 'sandbox-secret',
            'token_url' => 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/GetAccessToken',
            'checkout_url' => 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/PostTransaction',
            'merchant_name' => 'CHACHA',
            'success_url' => 'https://chachaprime.com/payments/payfast/success',
            'failure_url' => 'https://chachaprime.com/payments/payfast/failure',
            'callback_url' => 'https://chachaprime.com/api/v1/payments/payfast/callback',
        ]);
    }

    public function test_it_requests_a_sandbox_token_and_builds_hosted_checkout_fields(): void
    {
        $this->configureSandbox();
        Http::fake([
            'ipguat.apps.net.pk/*' => Http::response([
                'MERCHANT_ID' => 'sandbox-merchant',
                'ACCESS_TOKEN' => 'sandbox-access-token',
            ], 200),
        ]);

        $result = app(PayFastPakistanHostedCheckout::class)->createCheckout(
            new PaymentCheckoutRequest(
                orderNumber: 'CH-20261229-TEST1234',
                amountMinor: 125050,
                currencyCode: 'PKR',
                idempotencyKey: 'chacha-order-1-attempt-1',
            ),
            'customer@example.test',
            '+923001234567',
        );

        $this->assertSame(
            'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/PostTransaction',
            $result['action']
        );
        $this->assertSame('POST', $result['method']);
        $this->assertSame('1250.50', $result['fields']['TXNAMT']);
        $this->assertSame('PKR', $result['fields']['CURRENCY_CODE']);
        $this->assertSame('CH-20261229-TEST1234', $result['fields']['BASKET_ID']);
        $this->assertSame('sandbox-access-token', $result['fields']['TOKEN']);
        $this->assertSame('https://chachaprime.com/api/v1/payments/payfast/callback', $result['fields']['CHECKOUT_URL']);

        Http::assertSent(fn ($request) =>
            $request->url() === 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/GetAccessToken'
            && $request['MERCHANT_ID'] === 'sandbox-merchant'
            && $request['SECURED_KEY'] === 'sandbox-secret'
            && $request['BASKET_ID'] === 'CH-20261229-TEST1234'
            && $request['TXNAMT'] === '1250.50'
            && $request['CURRENCY_CODE'] === 'PKR'
        );
    }

    public function test_it_fails_closed_when_integration_is_disabled(): void
    {
        $this->configureSandbox();
        config()->set('payfast.enabled', false);
        Http::fake();

        $this->expectException(RuntimeException::class);

        app(PayFastPakistanHostedCheckout::class)->createCheckout(
            new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
            'customer@example.test',
            '+923001234567',
        );
    }

    public function test_it_rejects_non_pkr_currency_before_network_access(): void
    {
        $this->configureSandbox();
        Http::fake();

        $this->expectException(RuntimeException::class);

        app(PayFastPakistanHostedCheckout::class)->createCheckout(
            new PaymentCheckoutRequest('CH-TEST', 10000, 'AED', 'key-1'),
            'customer@example.test',
            '+923001234567',
        );

        Http::assertNothingSent();
    }

    public function test_it_rejects_non_https_callback_urls_before_network_access(): void
    {
        $this->configureSandbox();
        config()->set('payfast.callback_url', 'http://example.test/callback');
        Http::fake();

        $this->expectException(RuntimeException::class);

        app(PayFastPakistanHostedCheckout::class)->createCheckout(
            new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
            'customer@example.test',
            '+923001234567',
        );

        Http::assertNothingSent();
    }


    public function test_it_rejects_non_official_token_endpoint_before_sending_merchant_credentials(): void
    {
        $this->configureSandbox();
        config()->set('payfast.token_url', 'https://attacker.example.test/collect');
        Http::fake();

        try {
            app(PayFastPakistanHostedCheckout::class)->createCheckout(
                new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
                'customer@example.test',
                '+923001234567',
            );
            $this->fail('Expected the non-official token endpoint to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('official sandbox endpoint', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_it_rejects_modified_official_endpoint_paths_before_network_access(): void
    {
        $this->configureSandbox();
        config()->set(
            'payfast.checkout_url',
            'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/OtherEndpoint'
        );
        Http::fake();

        try {
            app(PayFastPakistanHostedCheckout::class)->createCheckout(
                new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
                'customer@example.test',
                '+923001234567',
            );
            $this->fail('Expected the modified checkout endpoint to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('official sandbox endpoint', $exception->getMessage());
        }

        Http::assertNothingSent();
    }


    public function test_it_does_not_follow_token_endpoint_redirects(): void
    {
        $this->configureSandbox();
        Http::fake([
            'ipguat.apps.net.pk/*' => Http::response('', 302, [
                'Location' => 'https://redirect.example.test/capture',
            ]),
        ]);

        try {
            app(PayFastPakistanHostedCheckout::class)->createCheckout(
                new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
                'customer@example.test',
                '+923001234567',
            );
            $this->fail('Expected a redirect response to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('PayFast sandbox token request failed.', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_it_rejects_nonstandard_sandbox_endpoint_ports_before_network_access(): void
    {
        $this->configureSandbox();
        config()->set(
            'payfast.token_url',
            'https://ipguat.apps.net.pk:8443/Ecommerce/api/Transaction/GetAccessToken'
        );
        Http::fake();

        try {
            app(PayFastPakistanHostedCheckout::class)->createCheckout(
                new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
                'customer@example.test',
                '+923001234567',
            );
            $this->fail('Expected the nonstandard endpoint port to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('official sandbox endpoint', $exception->getMessage());
        }

        Http::assertNothingSent();
    }


    public function test_it_rejects_invalid_customer_email_before_network_access(): void
    {
        $this->configureSandbox();
        Http::fake();

        try {
            app(PayFastPakistanHostedCheckout::class)->createCheckout(
                new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
                'not-an-email',
                '+923001234567',
            );
            $this->fail('Expected an invalid email address to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('valid customer email', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_it_rejects_invalid_mobile_number_before_network_access(): void
    {
        $this->configureSandbox();
        Http::fake();

        try {
            app(PayFastPakistanHostedCheckout::class)->createCheckout(
                new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
                'customer@example.test',
                'call-me',
            );
            $this->fail('Expected an invalid mobile number to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('valid international customer mobile', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_it_rejects_unsafe_basket_reference_before_network_access(): void
    {
        $this->configureSandbox();
        Http::fake();

        try {
            app(PayFastPakistanHostedCheckout::class)->createCheckout(
                new PaymentCheckoutRequest('CH/TEST?amount=1', 10000, 'PKR', 'key-1'),
                'customer@example.test',
                '+923001234567',
            );
            $this->fail('Expected an unsafe order reference to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('order number', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_it_rejects_a_token_response_without_access_token(): void
    {
        $this->configureSandbox();
        Http::fake(['ipguat.apps.net.pk/*' => Http::response(['message' => 'invalid'], 200)]);

        $this->expectException(RuntimeException::class);

        app(PayFastPakistanHostedCheckout::class)->createCheckout(
            new PaymentCheckoutRequest('CH-TEST', 10000, 'PKR', 'key-1'),
            'customer@example.test',
            '+923001234567',
        );
    }
}

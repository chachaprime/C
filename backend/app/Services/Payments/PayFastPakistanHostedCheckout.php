<?php

namespace App\Services\Payments;

use App\Data\Payments\PaymentCheckoutRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class PayFastPakistanHostedCheckout
{
    /**
     * Build a PayFast-hosted checkout POST.
     *
     * This intentionally does not mark an order paid and does not process
     * callbacks. PayFast's published guide does not specify enough callback
     * verification/status-inquiry detail to safely implement those steps.
     *
     * @return array{action: string, method: string, fields: array<string, string>}
     */
    public function createCheckout(
        PaymentCheckoutRequest $request,
        string $customerEmail,
        string $customerMobile,
    ): array {
        $config = config('payfast');

        if (! ($config['enabled'] ?? false) || ($config['mode'] ?? 'sandbox') !== 'sandbox') {
            throw new RuntimeException('PayFast integration is disabled or not in sandbox mode.');
        }

        if (blank($config['merchant_id'] ?? null) || blank($config['secured_key'] ?? null)) {
            throw new RuntimeException('PayFast sandbox merchant credentials are not configured.');
        }

        if ($request->currencyCode !== 'PKR') {
            throw new RuntimeException('PayFast Pakistan hosted checkout is restricted to PKR.');
        }

        $officialSandboxEndpoints = [
            'token_url' => '/Ecommerce/api/Transaction/GetAccessToken',
            'checkout_url' => '/Ecommerce/api/Transaction/PostTransaction',
        ];

        foreach ($officialSandboxEndpoints as $key => $path) {
            if (! $this->isOfficialSandboxEndpoint($config[$key] ?? null, $path)) {
                throw new RuntimeException("PayFast {$key} must use the documented official sandbox endpoint.");
            }
        }

        foreach (['success_url', 'failure_url', 'callback_url'] as $key) {
            $url = $config[$key] ?? null;
            if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
                || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
                throw new RuntimeException("A valid HTTPS PayFast {$key} setting is required.");
            }
        }

        if (filter_var($customerEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('A valid customer email address is required for PayFast checkout.');
        }

        if (! is_string($customerMobile) || ! preg_match('/^\\+?[0-9]{7,20}$/', $customerMobile)) {
            throw new RuntimeException('A valid international customer mobile number is required for PayFast checkout.');
        }

        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $request->orderNumber)) {
            throw new RuntimeException('The order number contains unsupported characters or is too long for PayFast.');
        }

        $amount = $this->formatMinorAmount($request->amountMinor);

        $response = Http::asForm()
            ->acceptJson()
            ->withoutRedirecting()
            ->timeout(15)
            ->post($config['token_url'], [
                'MERCHANT_ID' => (string) $config['merchant_id'],
                'SECURED_KEY' => (string) $config['secured_key'],
                'BASKET_ID' => $request->orderNumber,
                'TXNAMT' => $amount,
                'CURRENCY_CODE' => 'PKR',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('PayFast sandbox token request failed.');
        }

        $accessToken = $response->json('ACCESS_TOKEN');
        if (! is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('PayFast sandbox did not return an access token.');
        }

        return [
            'action' => $config['checkout_url'],
            'method' => 'POST',
            'fields' => [
                'CURRENCY_CODE' => 'PKR',
                'MERCHANT_ID' => (string) $config['merchant_id'],
                'MERCHANT_NAME' => (string) $config['merchant_name'],
                'TOKEN' => $accessToken,
                'BASKET_ID' => $request->orderNumber,
                'TXNAMT' => $amount,
                'ORDER_DATE' => now()->format('Y-m-d H:i:s'),
                'SUCCESS_URL' => (string) $config['success_url'],
                'FAILURE_URL' => (string) $config['failure_url'],
                'CHECKOUT_URL' => (string) $config['callback_url'],
                'CUSTOMER_EMAIL_ADDRESS' => $customerEmail,
                'CUSTOMER_MOBILE_NO' => $customerMobile,
                // PayFast's published guide describes these as merchant-supplied
                // random values. They are not treated as callback signatures.
                'SIGNATURE' => Str::random(40),
                'VERSION' => 'CHACHA-SANDBOX-1.0',
                'TXNDESC' => 'CHACHA order '.$request->orderNumber,
                'PROCCODE' => '00',
                'TRAN_TYPE' => 'ECOMM_PURCHASE',
            ],
        ];
    }

    private function isOfficialSandboxEndpoint(mixed $url, string $expectedPath): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && strtolower((string) parse_url($url, PHP_URL_HOST)) === 'ipguat.apps.net.pk'
            && parse_url($url, PHP_URL_PATH) === $expectedPath
            && parse_url($url, PHP_URL_USER) === null
            && parse_url($url, PHP_URL_PASS) === null
            && in_array(parse_url($url, PHP_URL_PORT), [null, 443], true)
            && parse_url($url, PHP_URL_QUERY) === null
            && parse_url($url, PHP_URL_FRAGMENT) === null;
    }

    private function formatMinorAmount(int $amountMinor): string
    {
        return intdiv($amountMinor, 100).'.'.str_pad((string) ($amountMinor % 100), 2, '0', STR_PAD_LEFT);
    }
}

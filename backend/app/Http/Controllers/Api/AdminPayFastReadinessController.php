<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class AdminPayFastReadinessController extends Controller
{
    public function show(): JsonResponse
    {
        $https = static fn ($value): bool => is_string($value)
            && filter_var($value, FILTER_VALIDATE_URL)
            && parse_url($value, PHP_URL_SCHEME) === 'https';

        $officialSandboxEndpoint = static fn ($value, string $path): bool => $https($value)
            && strtolower((string) parse_url($value, PHP_URL_HOST)) === 'ipguat.apps.net.pk'
            && parse_url($value, PHP_URL_PATH) === $path;

        $checks = [
            'sandbox_mode' => config('payfast.mode') === 'sandbox',
            'merchant_id_configured' => filled(config('payfast.merchant_id')),
            'secured_key_configured' => filled(config('payfast.secured_key')),
            'token_endpoint_https' => $https(config('payfast.token_url')),
            'token_endpoint_official_sandbox' => $officialSandboxEndpoint(
                config('payfast.token_url'),
                '/Ecommerce/api/Transaction/GetAccessToken'
            ),
            'checkout_endpoint_https' => $https(config('payfast.checkout_url')),
            'checkout_endpoint_official_sandbox' => $officialSandboxEndpoint(
                config('payfast.checkout_url'),
                '/Ecommerce/api/Transaction/PostTransaction'
            ),
            'success_url_https' => $https(config('payfast.success_url')),
            'failure_url_https' => $https(config('payfast.failure_url')),
            'callback_url_https' => $https(config('payfast.callback_url')),
            'callback_verification_documented' => false,
            'transaction_inquiry_documented' => false,
            'verified_callback_route_available' => false,
        ];

        $configurationReady = collect($checks)->only([
            'sandbox_mode',
            'merchant_id_configured',
            'secured_key_configured',
            'token_endpoint_https',
            'token_endpoint_official_sandbox',
            'checkout_endpoint_https',
            'checkout_endpoint_official_sandbox',
            'success_url_https',
            'failure_url_https',
            'callback_url_https',
        ])->every(fn (bool $passed): bool => $passed);

        return response()->json([
            'provider' => 'PayFast Pakistan',
            'mode' => config('payfast.mode', 'sandbox'),
            'enabled' => (bool) config('payfast.enabled', false),
            'merchant_name' => config('payfast.merchant_name', 'CHACHA'),
            'configuration_ready' => $configurationReady,
            'sandbox_checkout_allowed' => false,
            'block_reason' => 'Callback verification, transaction inquiry and a verified callback route must be implemented and tested before checkout can be enabled.',
            'checks' => $checks,
            'secrets_exposed' => false,
        ]);
    }
}

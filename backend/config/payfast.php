<?php

return [
    /*
    |--------------------------------------------------------------------------
    | PayFast Pakistan hosted checkout (sandbox scaffold)
    |--------------------------------------------------------------------------
    | This adapter is disabled by default. It only supports the sandbox
    | endpoint documented in PayFast's published hosted-checkout guide.
    | Do not add production endpoints here until merchant onboarding and
    | callback verification documentation have been approved.
    */
    'enabled' => (bool) env('PAYFAST_ENABLED', false),
    'mode' => env('PAYFAST_MODE', 'sandbox'),
    'merchant_id' => env('PAYFAST_MERCHANT_ID'),
    'secured_key' => env('PAYFAST_SECURED_KEY'),

    'token_url' => env(
        'PAYFAST_SANDBOX_TOKEN_URL',
        'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/GetAccessToken'
    ),
    'checkout_url' => env(
        'PAYFAST_SANDBOX_CHECKOUT_URL',
        'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/PostTransaction'
    ),

    'merchant_name' => env('PAYFAST_MERCHANT_NAME', 'CHACHA'),
    'success_url' => env('PAYFAST_SUCCESS_URL'),
    'failure_url' => env('PAYFAST_FAILURE_URL'),
    'callback_url' => env('PAYFAST_CHECKOUT_CALLBACK_URL'),
];

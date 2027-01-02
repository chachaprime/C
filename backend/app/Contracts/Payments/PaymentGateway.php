<?php

namespace App\Contracts\Payments;

use App\Data\Payments\PaymentCheckoutRequest;
use App\Data\Payments\PaymentCheckoutSession;
use App\Data\Payments\PaymentProviderPayment;
use App\Data\Payments\VerifiedPaymentEvent;

interface PaymentGateway
{
    /**
     * Stable internal provider key, not a merchant credential or display name.
     */
    public function providerCode(): string;

    /**
     * Create a provider checkout session using a server-calculated amount.
     * Implementations must pass the supplied idempotency key where supported.
     */
    public function createCheckout(PaymentCheckoutRequest $request): PaymentCheckoutSession;

    /**
     * Retrieve the current provider-side state for a known provider reference.
     */
    public function retrievePayment(string $providerReference): PaymentProviderPayment;

    /**
     * Verify the provider-specific webhook signature against the exact raw body.
     * Return an event only after provider authentication and schema validation.
     * Implementations must follow that provider's official signing specification.
     */
    public function verifyWebhook(string $rawBody, array $headers): VerifiedPaymentEvent;
}

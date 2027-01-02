<?php

namespace App\Data\Payments;

final readonly class PaymentCheckoutSession
{
    public function __construct(
        public string $providerReference,
        public PaymentStatus $status,
        public ?string $checkoutUrl = null,
        public ?string $expiresAt = null,
    ) {
    }
}

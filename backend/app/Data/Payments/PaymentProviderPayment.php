<?php

namespace App\Data\Payments;

final readonly class PaymentProviderPayment
{
    public function __construct(
        public string $providerReference,
        public PaymentStatus $status,
        public int $amountMinor,
        public string $currencyCode,
    ) {
    }
}

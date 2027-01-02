<?php

namespace App\Data\Payments;

use InvalidArgumentException;

final readonly class PaymentCheckoutRequest
{
    public function __construct(
        public string $orderNumber,
        public int $amountMinor,
        public string $currencyCode,
        public string $idempotencyKey,
        public ?string $returnUrl = null,
        public ?string $cancelUrl = null,
        public array $metadata = [],
    ) {
        if ($orderNumber === '') {
            throw new InvalidArgumentException('An order number is required.');
        }

        if ($amountMinor < 1) {
            throw new InvalidArgumentException('Payment amount must be a positive integer in minor units.');
        }

        if (! preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            throw new InvalidArgumentException('Currency code must be a three-letter uppercase ISO code.');
        }

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new InvalidArgumentException('A valid idempotency key is required.');
        }
    }
}

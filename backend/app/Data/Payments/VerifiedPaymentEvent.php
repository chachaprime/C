<?php

namespace App\Data\Payments;

use InvalidArgumentException;

final readonly class VerifiedPaymentEvent
{
    public function __construct(
        public string $providerEventId,
        public string $eventType,
        public string $providerReference,
        public PaymentStatus $status,
        public int $amountMinor,
        public string $currencyCode,
        public string $payloadSha256,
        public ?string $occurredAt = null,
    ) {
        if ($providerEventId === '' || $eventType === '' || $providerReference === '') {
            throw new InvalidArgumentException('Verified provider events require event, type and transaction references.');
        }

        if ($amountMinor < 0) {
            throw new InvalidArgumentException('Event amount cannot be negative.');
        }

        if (! preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            throw new InvalidArgumentException('Currency code must be a three-letter uppercase ISO code.');
        }

        if (! preg_match('/^[a-f0-9]{64}$/', $payloadSha256)) {
            throw new InvalidArgumentException('A SHA-256 payload hash is required.');
        }
    }
}

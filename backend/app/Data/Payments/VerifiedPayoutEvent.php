<?php

namespace App\Data\Payments;

use InvalidArgumentException;

final readonly class VerifiedPayoutEvent
{
    public function __construct(
        public string $providerEventId,
        public string $eventType,
        public string $payoutNumber,
        public string $providerReference,
        public bool $succeeded,
        public int $amountMinor,
        public string $currencyCode,
        public string $payloadSha256,
        public ?string $failureCode = null,
        public ?string $occurredAt = null,
    ) {
        if ($providerEventId === '' || strlen($providerEventId) > 191
            || $eventType === '' || strlen($eventType) > 120
            || $payoutNumber === '' || strlen($payoutNumber) > 40
            || $providerReference === '' || strlen($providerReference) > 191) {
            throw new InvalidArgumentException('Verified payout events require valid event, payout and provider references.');
        }

        if ($amountMinor <= 0 || ! preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            throw new InvalidArgumentException('Verified payout amount or currency is invalid.');
        }

        if (! preg_match('/^[a-f0-9]{64}$/', $payloadSha256)) {
            throw new InvalidArgumentException('A SHA-256 payload hash is required.');
        }

        if ($failureCode !== null && ! preg_match('/^[a-z0-9_]{2,64}$/', $failureCode)) {
            throw new InvalidArgumentException('Payout failure code is invalid.');
        }
    }
}

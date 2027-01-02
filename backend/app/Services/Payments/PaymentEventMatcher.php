<?php

namespace App\Services\Payments;

use App\Data\Payments\VerifiedPaymentEvent;
use InvalidArgumentException;

final class PaymentEventMatcher
{
    /**
     * Ensure an authenticated provider event belongs to the expected internal
     * payment attempt before any financial state transition is considered.
     */
    public function assertMatches(
        VerifiedPaymentEvent $event,
        string $expectedProviderReference,
        int $expectedAmountMinor,
        string $expectedCurrencyCode,
    ): void {
        if ($expectedProviderReference === '' || $expectedAmountMinor <= 0
            || ! preg_match('/^[A-Z]{3}$/', $expectedCurrencyCode)) {
            throw new InvalidArgumentException('Expected payment context is invalid.');
        }

        if (! hash_equals($expectedProviderReference, $event->providerReference)) {
            throw new InvalidArgumentException('Provider transaction reference does not match the payment attempt.');
        }

        if ($event->amountMinor !== $expectedAmountMinor) {
            throw new InvalidArgumentException('Provider event amount does not match the payment attempt.');
        }

        if (! hash_equals($expectedCurrencyCode, $event->currencyCode)) {
            throw new InvalidArgumentException('Provider event currency does not match the payment attempt.');
        }
    }
}

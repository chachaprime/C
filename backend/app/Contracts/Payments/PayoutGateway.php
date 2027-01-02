<?php

namespace App\Contracts\Payments;

use App\Data\Payments\VerifiedPayoutEvent;

interface PayoutGateway
{
    /** Stable internal provider key, never a credential or display label. */
    public function providerCode(): string;

    /**
     * Authenticate the exact raw body using the provider's official payout
     * webhook specification. Return only fully validated payout events.
     */
    public function verifyPayoutWebhook(string $rawBody, array $headers): VerifiedPayoutEvent;
}

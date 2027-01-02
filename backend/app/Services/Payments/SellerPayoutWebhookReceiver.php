<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PayoutGateway;
use App\Data\Payments\WebhookEventDisposition;
use InvalidArgumentException;

final class SellerPayoutWebhookReceiver
{
    public function __construct(private readonly SellerPayoutWebhookInbox $inbox)
    {
    }

    /** Verify exact raw body before allowing an event into the durable inbox. */
    public function receive(
        PayoutGateway $gateway,
        string $merchantAccountReference,
        string $environment,
        string $rawBody,
        array $headers,
    ): WebhookEventDisposition {
        if ($rawBody === '') {
            throw new InvalidArgumentException('Payout webhook request body cannot be empty.');
        }

        $event = $gateway->verifyPayoutWebhook($rawBody, $headers);
        if (! hash_equals(hash('sha256', $rawBody), $event->payloadSha256)) {
            throw new InvalidArgumentException('Verified payout event fingerprint does not match the exact request body.');
        }

        return $this->inbox->recordVerifiedEvent(
            $gateway->providerCode(),
            $merchantAccountReference,
            $environment,
            $event,
        );
    }
}

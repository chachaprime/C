<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGateway;
use App\Data\Payments\WebhookEventDisposition;
use InvalidArgumentException;

final class PaymentWebhookReceiver
{
    public function __construct(
        private readonly PaymentWebhookInbox $inbox,
    ) {
    }

    /**
     * Authenticate the exact raw request through the provider adapter before
     * the event is allowed into the durable inbox.
     */
    public function receive(
        PaymentGateway $gateway,
        string $merchantAccountReference,
        string $environment,
        string $rawBody,
        array $headers,
    ): WebhookEventDisposition {
        if ($rawBody === '') {
            throw new InvalidArgumentException('Webhook request body cannot be empty.');
        }

        $event = $gateway->verifyWebhook($rawBody, $headers);
        $rawBodyFingerprint = hash('sha256', $rawBody);

        if (! hash_equals($rawBodyFingerprint, $event->payloadSha256)) {
            throw new InvalidArgumentException('Verified event fingerprint does not match the exact webhook request body.');
        }

        return $this->inbox->recordVerifiedEvent(
            $gateway->providerCode(),
            $merchantAccountReference,
            $environment,
            $event,
        );
    }
}

<?php

namespace App\Services\Payments;

use App\Data\Payments\WebhookEventDisposition;
use InvalidArgumentException;

final class WebhookEventFingerprint
{
    /**
     * Compare an incoming authenticated event body with the hash already
     * recorded for the same provider/account/event identity.
     *
     * Persistence and unique constraints remain the caller's responsibility.
     */
    public function compare(?string $recordedPayloadSha256, string $incomingPayloadSha256): WebhookEventDisposition
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $incomingPayloadSha256)) {
            throw new InvalidArgumentException('Incoming webhook payload fingerprint must be a SHA-256 hash.');
        }

        if ($recordedPayloadSha256 === null) {
            return WebhookEventDisposition::New;
        }

        if (! preg_match('/^[a-f0-9]{64}$/', $recordedPayloadSha256)) {
            throw new InvalidArgumentException('Recorded webhook payload fingerprint is invalid.');
        }

        return hash_equals($recordedPayloadSha256, $incomingPayloadSha256)
            ? WebhookEventDisposition::Duplicate
            : WebhookEventDisposition::Conflict;
    }
}

<?php

namespace App\Services\Payments;

use App\Models\SellerPayoutRequest;
use App\Models\SellerPayoutRequestEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SellerPayoutProviderBindingService
{
    /**
     * Bind the payout to the provider's submission response. Call only from a
     * trusted server-side payout adapter after the provider accepts the transfer.
     */
    public function bindSubmission(
        int $payoutRequestId,
        string $providerCode,
        string $merchantAccountReference,
        string $environment,
        string $providerReference,
    ): SellerPayoutRequest {
        $providerCode = trim($providerCode);
        $merchantAccountReference = trim($merchantAccountReference);
        $providerReference = trim($providerReference);

        if (! preg_match('/^[a-z0-9_-]{2,64}$/', $providerCode)
            || $merchantAccountReference === '' || strlen($merchantAccountReference) > 128
            || ! in_array($environment, ['sandbox', 'live'], true)
            || $providerReference === '' || strlen($providerReference) > 191) {
            throw new InvalidArgumentException('Provider submission identity is invalid.');
        }

        return DB::transaction(function () use ($payoutRequestId, $providerCode, $merchantAccountReference, $environment, $providerReference): SellerPayoutRequest {
            $payout = SellerPayoutRequest::query()->whereKey($payoutRequestId)->lockForUpdate()->firstOrFail();

            if ($payout->status !== 'processing') {
                throw new InvalidArgumentException('Only processing payouts can be bound to a provider submission.');
            }

            if ($payout->provider_reference !== null) {
                $sameBinding = $payout->provider_reference === $providerReference
                    && $payout->provider_code === $providerCode
                    && $payout->merchant_account_ref === $merchantAccountReference
                    && $payout->provider_environment === $environment;

                if ($sameBinding) {
                    return $payout;
                }

                throw new InvalidArgumentException('Payout is already bound to a different provider submission.');
            }

            $payout->forceFill([
                'provider_reference' => $providerReference,
                'provider_code' => $providerCode,
                'merchant_account_ref' => $merchantAccountReference,
                'provider_environment' => $environment,
            ])->save();

            SellerPayoutRequestEvent::query()->create([
                'payout_request_id' => $payout->id,
                'actor_id' => null,
                'event_type' => 'provider_submission_bound',
                'from_status' => 'processing',
                'to_status' => 'processing',
                'note' => null,
                'metadata' => [
                    'provider_code' => $providerCode,
                    'merchant_account_ref' => $merchantAccountReference,
                    'environment' => $environment,
                    'provider_reference' => $providerReference,
                ],
                'created_at' => now(),
            ]);

            return $payout->fresh();
        }, attempts: 3);
    }
}

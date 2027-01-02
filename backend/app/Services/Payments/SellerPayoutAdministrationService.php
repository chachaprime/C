<?php

namespace App\Services\Payments;

use App\Models\PaymentLedgerJournal;
use App\Models\SellerPayoutRequest;
use App\Models\SellerPayoutRequestEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SellerPayoutAdministrationService
{
    public function review(
        int $payoutRequestId,
        int $reviewerId,
        string $decision,
        ?string $note = null,
    ): SellerPayoutRequest {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Payout decision must be approve or reject.');
        }

        return DB::transaction(function () use ($payoutRequestId, $reviewerId, $decision, $note): SellerPayoutRequest {
            $payout = SellerPayoutRequest::query()->whereKey($payoutRequestId)->lockForUpdate()->firstOrFail();
            if ($payout->status !== 'requested') {
                throw new InvalidArgumentException('Only requested payouts can be approved or rejected.');
            }
            if ($decision === 'approve' && (trim((string) $payout->payout_method) === '' || trim((string) $payout->destination_reference) === '')) {
                throw new InvalidArgumentException('A payout method and secure destination reference are required before approval.');
            }
            if ($decision === 'reject' && trim((string) $note) === '') {
                throw new InvalidArgumentException('A rejection reason is required.');
            }

            $next = $decision === 'approve' ? 'approved' : 'rejected';
            $payout->forceFill([
                'status' => $next,
                'reviewed_by' => $reviewerId,
                'review_note' => $note,
                'reviewed_at' => now(),
            ])->save();

            $this->event($payout, $reviewerId, $decision === 'approve' ? 'approved' : 'rejected', 'requested', $next, $note);

            return $payout->fresh();
        }, attempts: 3);
    }

    public function markProcessing(int $payoutRequestId, int $actorId, ?string $note = null): SellerPayoutRequest
    {
        return DB::transaction(function () use ($payoutRequestId, $actorId, $note): SellerPayoutRequest {
            $payout = SellerPayoutRequest::query()->whereKey($payoutRequestId)->lockForUpdate()->firstOrFail();
            if ($payout->status !== 'approved') {
                throw new InvalidArgumentException('Only approved payouts can enter processing.');
            }

            $payout->forceFill(['status' => 'processing'])->save();
            $this->event($payout, $actorId, 'processing_started', 'approved', 'processing', $note);

            return $payout->fresh();
        }, attempts: 3);
    }

    /**
     * Call only after a trusted provider adapter has authenticated and verified
     * the provider's final payout outcome. This method does not call a gateway.
     */
    public function recordVerifiedOutcome(
        int $payoutRequestId,
        bool $succeeded,
        string $providerReference,
        ?string $failureCode = null,
        array $verifiedMetadata = [],
    ): SellerPayoutRequest {
        $providerReference = trim($providerReference);
        if ($providerReference === '' || strlen($providerReference) > 191) {
            throw new InvalidArgumentException('A verified provider reference is required.');
        }

        return DB::transaction(function () use (
            $payoutRequestId,
            $succeeded,
            $providerReference,
            $failureCode,
            $verifiedMetadata,
        ): SellerPayoutRequest {
            $payout = SellerPayoutRequest::query()->whereKey($payoutRequestId)->lockForUpdate()->firstOrFail();

            if (in_array($payout->status, ['paid', 'failed'], true)) {
                if ($payout->provider_reference === $providerReference
                    && $payout->status === ($succeeded ? 'paid' : 'failed')) {
                    return $payout;
                }
                throw new InvalidArgumentException('Payout already has a different final outcome.');
            }

            if ($payout->status !== 'processing') {
                throw new InvalidArgumentException('Only processing payouts can receive a final provider outcome.');
            }

            if (!$succeeded) {
                $payout->forceFill([
                    'status' => 'failed',
                    'provider_reference' => $providerReference,
                    'failure_code' => $failureCode,
                    'processed_at' => now(),
                    'metadata' => array_merge($payout->metadata ?? [], ['verified_provider' => $verifiedMetadata]),
                ])->save();

                $this->event($payout, null, 'provider_failed', 'processing', 'failed', $failureCode, $verifiedMetadata);

                return $payout->fresh();
            }

            $journal = PaymentLedgerJournal::query()->create([
                'journal_number' => 'CH-WD-'.$payout->id,
                'source_type' => 'seller_payout',
                'source_id' => $payout->id,
                'order_id' => null,
                'payment_attempt_id' => null,
                'provider_code' => null,
                'merchant_account_ref' => null,
                'provider_reference' => $providerReference,
                'currency_code' => $payout->currency_code,
                'effective_at' => now(),
                'recorded_at' => now(),
                'status' => 'posted',
                'metadata' => ['payout_number' => $payout->payout_number, 'verified_provider' => $verifiedMetadata],
            ]);

            $now = now();
            $journal->postings()->createMany([
                [
                    'account_code' => 'seller_wallet_payable',
                    'direction' => 'debit',
                    'amount_minor' => $payout->amount_minor,
                    'currency_code' => $payout->currency_code,
                    'created_at' => $now,
                ],
                [
                    'account_code' => 'payment_gateway_clearing',
                    'direction' => 'credit',
                    'amount_minor' => $payout->amount_minor,
                    'currency_code' => $payout->currency_code,
                    'created_at' => $now,
                ],
            ]);

            $payout->walletAccount()->firstOrFail()->entries()->create([
                'business_id' => $payout->business_id,
                'entry_type' => 'seller_payout',
                'direction' => 'debit',
                'amount_minor' => $payout->amount_minor,
                'currency_code' => $payout->currency_code,
                'source_type' => 'seller_payout',
                'source_id' => $payout->id,
                'ledger_journal_id' => $journal->id,
                'description' => 'Seller payout '.$payout->payout_number,
                'posted_at' => $now,
            ]);

            $payout->forceFill([
                'status' => 'paid',
                'provider_reference' => $providerReference,
                'failure_code' => null,
                'processed_at' => $now,
                'metadata' => array_merge($payout->metadata ?? [], ['verified_provider' => $verifiedMetadata]),
            ])->save();

            $this->event($payout, null, 'provider_paid', 'processing', 'paid', null, [
                'provider_reference' => $providerReference,
            ]);

            return $payout->fresh();
        }, attempts: 3);
    }

    private function event(
        SellerPayoutRequest $payout,
        ?int $actorId,
        string $type,
        string $from,
        string $to,
        ?string $note = null,
        array $metadata = [],
    ): void {
        SellerPayoutRequestEvent::query()->create([
            'payout_request_id' => $payout->id,
            'actor_id' => $actorId,
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
            'metadata' => $metadata ?: null,
            'created_at' => now(),
        ]);
    }
}

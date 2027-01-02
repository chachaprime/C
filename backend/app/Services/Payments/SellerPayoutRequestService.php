<?php

namespace App\Services\Payments;

use App\Models\SellerPayoutRequest;
use App\Models\SellerWalletAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class SellerPayoutRequestService
{
    /**
     * Reserve an amount from the seller's available wallet balance.
     * This creates a request only; it never initiates an external transfer.
     */
    public function request(
        int $walletAccountId,
        int $amountMinor,
        string $idempotencyKey,
        ?int $requestedBy = null,
        ?string $payoutMethod = null,
        ?string $destinationReference = null,
    ): SellerPayoutRequest {
        $idempotencyKey = trim($idempotencyKey);

        if ($amountMinor < 1) {
            throw new InvalidArgumentException('Payout amount must be at least one minor currency unit.');
        }
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new InvalidArgumentException('A valid payout idempotency key is required.');
        }
        if ($payoutMethod !== null && strlen($payoutMethod) > 32) {
            throw new InvalidArgumentException('Payout method is too long.');
        }
        if ($destinationReference !== null && strlen($destinationReference) > 191) {
            throw new InvalidArgumentException('Payout destination reference is too long.');
        }

        return DB::transaction(function () use (
            $walletAccountId,
            $amountMinor,
            $idempotencyKey,
            $requestedBy,
            $payoutMethod,
            $destinationReference,
        ): SellerPayoutRequest {
            $wallet = SellerWalletAccount::query()
                ->whereKey($walletAccountId)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = SellerPayoutRequest::query()
                ->where('wallet_account_id', $wallet->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                if ($existing->amount_minor !== $amountMinor
                    || $existing->currency_code !== $wallet->currency_code) {
                    throw new InvalidArgumentException('Payout idempotency key was already used with different details.');
                }

                return $existing;
            }

            if ($wallet->status !== 'active') {
                throw new InvalidArgumentException('Seller wallet is not active.');
            }

            $credits = (int) $wallet->entries()->where('direction', 'credit')->sum('amount_minor');
            $debits = (int) $wallet->entries()->where('direction', 'debit')->sum('amount_minor');
            $reserved = (int) SellerPayoutRequest::query()
                ->where('wallet_account_id', $wallet->id)
                ->whereIn('status', ['requested', 'approved', 'processing'])
                ->sum('amount_minor');

            $available = $credits - $debits - $reserved;
            if ($amountMinor > $available) {
                throw new InvalidArgumentException('Payout amount exceeds the available seller wallet balance.');
            }

            return SellerPayoutRequest::query()->create([
                'payout_number' => 'CH-PAY-'.Str::upper((string) Str::ulid()),
                'wallet_account_id' => $wallet->id,
                'business_id' => $wallet->business_id,
                'requested_by' => $requestedBy,
                'amount_minor' => $amountMinor,
                'currency_code' => $wallet->currency_code,
                'status' => 'requested',
                'idempotency_key' => $idempotencyKey,
                'payout_method' => $payoutMethod,
                'destination_reference' => $destinationReference,
                'requested_at' => now(),
            ]);
        }, attempts: 3);
    }
}

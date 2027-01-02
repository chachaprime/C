<?php

namespace App\Services;

use App\Models\CustomerStoreCreditTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerStoreCreditService
{
    public function balance(int $userId, string $currency): int
    {
        return (int) CustomerStoreCreditTransaction::query()->where('user_id',$userId)->where('currency_code',strtoupper($currency))->sum('amount_minor');
    }

    public function calculateRedemption(int $userId, string $currency, int $requestedMinor, int $amountDueMinor): int
    {
        if ($requestedMinor < 0) {
            throw ValidationException::withMessages(['store_credit_minor' => ['Store credit amount cannot be negative.']]);
        }
        return min($requestedMinor, $this->balance($userId, $currency), max(0, $amountDueMinor));
    }

    public function redeemForOrder(int $userId, int $orderId, string $currency, int $amountMinor): ?CustomerStoreCreditTransaction
    {
        if ($amountMinor < 1) return null;
        return DB::transaction(function () use ($userId, $orderId, $currency, $amountMinor): CustomerStoreCreditTransaction {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $key = 'order-'.$orderId.'-redeem';
            $existing = CustomerStoreCreditTransaction::query()->where('user_id',$userId)->where('currency_code',strtoupper($currency))->where('idempotency_key',$key)->first();
            if ($existing) return $existing;
            if ($this->balance($userId,$currency) < $amountMinor) {
                throw ValidationException::withMessages(['store_credit_minor' => ['Your store credit balance changed. Please refresh checkout.']]);
            }
            return CustomerStoreCreditTransaction::query()->create([
                'user_id'=>$userId,'order_id'=>$orderId,'entry_type'=>'order_redeem','amount_minor'=>-$amountMinor,
                'currency_code'=>strtoupper($currency),'description'=>'Store credit applied to order '.$orderId,'idempotency_key'=>$key,
            ]);
        }, attempts: 3);
    }

    public function restoreForCancelledOrder(int $userId, int $orderId, string $currency, int $amountMinor): ?CustomerStoreCreditTransaction
    {
        if ($amountMinor < 1) return null;
        return DB::transaction(function () use ($userId, $orderId, $currency, $amountMinor): ?CustomerStoreCreditTransaction {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $redemption = CustomerStoreCreditTransaction::query()->where('user_id',$userId)->where('order_id',$orderId)->where('entry_type','order_redeem')->where('currency_code',strtoupper($currency))->first();
            if (! $redemption) return null;
            $restoreKey = 'order-'.$orderId.'-cancel-restore';
            $existing = CustomerStoreCreditTransaction::query()->where('user_id',$userId)->where('currency_code',strtoupper($currency))->where('idempotency_key',$restoreKey)->first();
            if ($existing) return $existing;
            $restoreAmount = min($amountMinor, abs((int) $redemption->amount_minor));
            if ($restoreAmount < 1) return null;
            return CustomerStoreCreditTransaction::query()->create([
                'user_id'=>$userId,'order_id'=>$orderId,'entry_type'=>'order_cancel_restore','amount_minor'=>$restoreAmount,
                'currency_code'=>strtoupper($currency),'description'=>'Store credit restored for cancelled order '.$orderId,'idempotency_key'=>$restoreKey,
            ]);
        }, attempts: 3);
    }

    public function adjust(int $userId, int $amountMinor, string $currency, string $description, string $key, ?int $actorId = null): CustomerStoreCreditTransaction
    {
        if ($amountMinor === 0 || !preg_match('/^[A-Z]{3}$/',strtoupper($currency)) || $key === '') {
            throw ValidationException::withMessages(['store_credit' => ['A non-zero amount, valid currency and idempotency key are required.']]);
        }
        return DB::transaction(function() use($userId,$amountMinor,$currency,$description,$key,$actorId): CustomerStoreCreditTransaction {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $existing = CustomerStoreCreditTransaction::query()->where('user_id',$userId)->where('currency_code',strtoupper($currency))->where('idempotency_key',$key)->first();
            if ($existing) {
                if ((int)$existing->amount_minor !== $amountMinor || $existing->description !== $description) {
                    throw ValidationException::withMessages(['idempotency_key' => ['This key was already used with different credit details.']]);
                }
                return $existing;
            }
            $balance = $this->balance($userId,strtoupper($currency));
            if ($balance + $amountMinor < 0) {
                throw ValidationException::withMessages(['amount_minor' => ['This adjustment cannot make store credit negative.']]);
            }
            return CustomerStoreCreditTransaction::query()->create([
                'user_id'=>$userId,'created_by'=>$actorId,'entry_type'=>$amountMinor > 0 ? 'admin_credit' : 'admin_debit',
                'amount_minor'=>$amountMinor,'currency_code'=>strtoupper($currency),'description'=>$description,'idempotency_key'=>$key,
            ]);
        }, attempts: 3);
    }
}

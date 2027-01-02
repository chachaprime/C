<?php

namespace App\Services;

use App\Models\LoyaltySetting;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class LoyaltyService
{
    public function settings(): LoyaltySetting
    {
        return LoyaltySetting::query()->firstOrCreate(['id' => 1], [
            'points_per_currency_unit' => 1,
            'points_value_per_currency_unit' => 100,
            'maximum_redemption_percent' => 20,
            'is_active' => true,
        ]);
    }

    public function balance(int $userId): int
    {
        return (int) LoyaltyTransaction::query()->where('user_id', $userId)->sum('points');
    }

    public function awardForDeliveredOrder(Order $order): ?LoyaltyTransaction
    {
        return DB::transaction(function () use ($order): ?LoyaltyTransaction {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->items()->where('fulfillment_status', '!=', 'delivered')->exists()) return null;
            $settings = $this->settings();
            if (! $settings->is_active) return null;
            $eligibleAmount = max(0, (float) $order->subtotal - (float) $order->discount_total);
            $points = (int) floor($eligibleAmount * $settings->points_per_currency_unit);
            if ($points < 1) return null;

            return LoyaltyTransaction::query()->firstOrCreate(
                ['order_id' => $order->id, 'entry_type' => 'earn'],
                ['user_id' => $order->user_id, 'points' => $points, 'description' => 'Points earned for delivered order '.$order->order_number]
            );
        });
    }

    public function calculateRedemption(int $userId, int $requestedPoints, float $subtotal): array
    {
        $settings = $this->settings();
        if ($requestedPoints < 0 || $requestedPoints > $this->balance($userId)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['redeem_points' => ['You do not have enough loyalty points.']]);
        }
        if (! $settings->is_active || $requestedPoints === 0) return ['points' => 0, 'discount' => 0.0];
        $maximumDiscount = round($subtotal * ($settings->maximum_redemption_percent / 100), 2);
        $maximumPoints = (int) floor($maximumDiscount * $settings->points_value_per_currency_unit);
        $points = min($requestedPoints, $maximumPoints);
        return ['points' => $points, 'discount' => round($points / max(1, $settings->points_value_per_currency_unit), 2)];
    }

    public function redeemForOrder(int $userId, Order $order, int $points): ?LoyaltyTransaction
    {
        if ($points < 1) return null;
        return DB::transaction(function () use ($userId, $order, $points): LoyaltyTransaction {
            $balance = (int) LoyaltyTransaction::query()->where('user_id', $userId)->lockForUpdate()->sum('points');
            if ($points > $balance) {
                throw \Illuminate\Validation\ValidationException::withMessages(['redeem_points' => ['Your loyalty points balance changed. Please refresh checkout.']]);
            }
            return LoyaltyTransaction::query()->firstOrCreate(
                ['order_id' => $order->id, 'entry_type' => 'redeem'],
                ['user_id' => $userId, 'points' => -$points, 'description' => 'Points redeemed on order '.$order->order_number]
            );
        });
    }
}

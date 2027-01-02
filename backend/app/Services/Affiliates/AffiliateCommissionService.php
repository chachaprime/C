<?php

namespace App\Services\Affiliates;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AffiliateCommissionService
{
    /**
     * Record one pending affiliate commission once an attributed order is paid
     * and every item is delivered. Returns false when the order is not eligible.
     */
    public function recordEligibleForOrder(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId): bool {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();
            if (! $order || strtolower((string) $order->payment_status) !== 'paid'
                || ! $order->items()->exists()
                || $order->items()->where('fulfillment_status', '!=', 'delivered')->exists()) {
                return false;
            }

            $attribution = DB::table('affiliate_attributions')
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->first();
            if (! $attribution || DB::table('affiliate_commissions')->where('order_id', $order->id)->exists()) {
                return false;
            }

            $rule = DB::table('affiliate_commission_rules')
                ->whereDate('effective_from', '<=', $order->created_at->toDateString())
                ->where(function ($period) use ($order): void {
                    $period->whereNull('effective_to')
                        ->orWhereDate('effective_to', '>=', $order->created_at->toDateString());
                })
                ->where(function ($state): void {
                    $state->where('is_active', true)->orWhereNotNull('effective_to');
                })
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->first();
            if (! $rule) {
                return false;
            }

            $basisPoints = $this->rateToBasisPoints((string) $rule->commission_rate);
            $subtotalMinor = $this->toMinorUnits((string) $order->subtotal);
            $commissionMinor = intdiv(($subtotalMinor * $basisPoints) + 5000, 10000);
            if ($commissionMinor < 1) {
                return false;
            }

            DB::table('affiliate_commissions')->insert([
                'affiliate_user_id' => $attribution->affiliate_user_id,
                'order_id' => $order->id,
                'reference' => 'AFF-ORDER-'.$order->id,
                'amount_minor' => $commissionMinor,
                'currency_code' => strtoupper((string) $order->currency_code),
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('affiliate_attributions')->where('id', $attribution->id)->update([
                'status' => 'commission_recorded',
                'commission_recorded_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        }, attempts: 3);
    }

    private function toMinorUnits(string $amount): int
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw new InvalidArgumentException('Order subtotal must have at most two decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function rateToBasisPoints(string $rate): int
    {
        if (! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $rate)) {
            throw new InvalidArgumentException('Affiliate commission rate is invalid.');
        }

        [$whole, $fraction] = array_pad(explode('.', $rate, 2), 2, '');
        $basisPoints = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($basisPoints < 1 || $basisPoints > 10000) {
            throw new InvalidArgumentException('Affiliate commission rate must be greater than zero and no more than 100 percent.');
        }

        return $basisPoints;
    }
}

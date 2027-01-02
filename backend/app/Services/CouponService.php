<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class CouponService
{
    public function calculate(string $code, User $user, float $subtotal, string $currency, ?int $countryId = null, bool $lock = false): array
    {
        $query = Coupon::query()->where('code', strtoupper(trim($code)));
        if ($lock) {
            $query->lockForUpdate();
        }
        $coupon = $query->first();
        $fail = fn () => throw ValidationException::withMessages(['coupon_code' => ['This coupon is invalid, expired, unavailable or does not meet its conditions.']]);

        if (! $coupon || ! $coupon->is_active || ($coupon->starts_at && $coupon->starts_at->isFuture()) || ($coupon->ends_at && $coupon->ends_at->isPast())) {
            $fail();
        }
        if ($coupon->currency_code && strtoupper($coupon->currency_code) !== strtoupper($currency)) $fail();
        if ($coupon->country_id && (int) $coupon->country_id !== (int) $countryId) $fail();
        if ($subtotal < (float) $coupon->minimum_subtotal) $fail();
        if ($coupon->usage_limit !== null && (int) $coupon->usage_count >= (int) $coupon->usage_limit) $fail();
        if ($coupon->usage_limit_per_user !== null && $coupon->redemptions()->where('user_id', $user->id)->count() >= (int) $coupon->usage_limit_per_user) $fail();

        $discount = $coupon->discount_type === 'percentage'
            ? $subtotal * ((float) $coupon->discount_value / 100)
            : (float) $coupon->discount_value;
        if ($coupon->maximum_discount !== null) $discount = min($discount, (float) $coupon->maximum_discount);
        $discount = round(min($subtotal, max(0, $discount)), 2);

        return ['coupon' => $coupon, 'discount' => $discount];
    }
}

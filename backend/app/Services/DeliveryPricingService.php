<?php

namespace App\Services;

use App\Models\CustomerAddress;
use App\Models\DeliveryRateCard;
use Illuminate\Validation\ValidationException;

class DeliveryPricingService
{
    public function quote(CustomerAddress $address, string $currency, float $subtotal): array
    {
        $rate = DeliveryRateCard::query()
            ->where('country_id', $address->country_id)
            ->where('currency_code', strtoupper($currency))
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('city_id', $address->city_id)->orWhereNull('city_id'))
            ->orderByRaw('CASE WHEN city_id = ? THEN 0 ELSE 1 END', [$address->city_id])
            ->first();

        if (! $rate) {
            throw ValidationException::withMessages([
                'shipping' => ['Delivery is not configured for this city and currency yet.'],
            ]);
        }

        $distanceKm = null;
        $fee = (float) $rate->base_fee;

        if ($rate->free_shipping_over !== null && $subtotal >= (float) $rate->free_shipping_over) {
            $fee = 0;
        } else {
            if (
                $rate->origin_latitude !== null && $rate->origin_longitude !== null
                && $address->latitude !== null && $address->longitude !== null
            ) {
                $distanceKm = $this->distanceKm(
                    (float) $rate->origin_latitude,
                    (float) $rate->origin_longitude,
                    (float) $address->latitude,
                    (float) $address->longitude,
                );
            }

            if ($distanceKm !== null && $rate->per_km_fee > 0) {
                $billableKm = max(0, $distanceKm - (float) $rate->included_km);
                $fee += $billableKm * (float) $rate->per_km_fee;
            }

            $fee = max($fee, (float) $rate->minimum_fee);
            if ($rate->maximum_fee !== null) {
                $fee = min($fee, (float) $rate->maximum_fee);
            }
        }

        return [
            'fee' => round($fee, 2),
            'currency_code' => strtoupper($currency),
            'rate_card_id' => $rate->id,
            'distance_km' => $distanceKm === null ? null : round($distanceKm, 2),
        ];
    }

    private function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371.0088;
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lonDelta / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}

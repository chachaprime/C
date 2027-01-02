<?php

namespace App\Services;

use App\Models\DeliveryAssignment;
use App\Models\DistributorSalesDelivery;
use App\Models\RiderCommissionRule;
use App\Models\RiderEarningEntry;
use Illuminate\Support\Str;

class RiderEarningsService
{
    public function creditMarketplaceDelivery(DeliveryAssignment $delivery): ?RiderEarningEntry
    {
        $delivery->loadMissing('order');
        $currency = strtoupper((string) $delivery->order?->currency_code);

        return $this->credit(
            (int) $delivery->rider_id,
            'marketplace',
            $currency,
            ['delivery_assignment_id' => $delivery->id],
            'Marketplace delivery '.$delivery->tracking_code,
            $delivery->delivered_at ?? now(),
        );
    }

    public function creditDistributorDelivery(DistributorSalesDelivery $delivery): ?RiderEarningEntry
    {
        $delivery->loadMissing('order');
        $currency = strtoupper((string) $delivery->order?->currency_code);

        return $this->credit(
            (int) $delivery->rider_id,
            'distributor',
            $currency,
            ['distributor_sales_delivery_id' => $delivery->id],
            'Wholesale delivery '.$delivery->tracking_code,
            $delivery->delivered_at ?? now(),
        );
    }

    private function credit(int $riderId, string $deliveryType, string $currency, array $deliveryKey, string $description, $earnedAt): ?RiderEarningEntry
    {
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }

        $rule = RiderCommissionRule::query()
            ->where('delivery_type', $deliveryType)
            ->where('currency_code', $currency)
            ->where('is_active', true)
            ->first();

        if (! $rule || $rule->commission_amount_minor < 1) {
            return null;
        }

        return RiderEarningEntry::query()->firstOrCreate(
            $deliveryKey,
            [
                'rider_id' => $riderId,
                'delivery_type' => $deliveryType,
                'entry_type' => 'credit',
                'status' => 'available',
                'amount_minor' => $rule->commission_amount_minor,
                'currency_code' => $currency,
                'reference' => 'RDE-'.Str::upper(Str::random(18)),
                'description' => $description,
                'earned_at' => $earnedAt,
            ],
        );
    }
}

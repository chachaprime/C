<?php

namespace Tests\Feature\Api;

use App\Models\City;
use App\Models\Country;
use App\Models\DeliveryRateCard;
use App\Models\User;
use App\Services\DeliveryPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveryPricingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_fee_uses_city_rate_and_haversine_distance(): void
    {
        $country = Country::query()->create([
            'code' => 'PK', 'name' => 'Pakistan', 'currency_code' => 'PKR', 'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $country->id, 'name' => 'Lahore', 'slug' => 'lahore', 'is_active' => true,
        ]);
        $address = User::factory()->create()->addresses()->create([
            'recipient_name' => 'Test',
            'phone' => '+92000000000',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address_line_1' => 'Test address',
            'latitude' => 31.5300,
            'longitude' => 74.3587,
        ]);
        DeliveryRateCard::query()->create([
            'country_id' => $country->id,
            'city_id' => $city->id,
            'currency_code' => 'PKR',
            'base_fee' => 100,
            'per_km_fee' => 20,
            'minimum_fee' => 100,
            'included_km' => 2,
            'origin_latitude' => 31.5204,
            'origin_longitude' => 74.3587,
            'is_active' => true,
        ]);

        $quote = app(DeliveryPricingService::class)->quote($address, 'PKR', 500);

        $this->assertGreaterThan(1, $quote['distance_km']);
        $this->assertSame(100.0, $quote['fee']);
        $this->assertSame('PKR', $quote['currency_code']);
    }

    public function test_free_shipping_threshold_overrides_distance_fee(): void
    {
        $country = Country::query()->create([
            'code' => 'CN', 'name' => 'China', 'currency_code' => 'CNY', 'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $country->id, 'name' => 'Yiwu', 'slug' => 'yiwu', 'is_active' => true,
        ]);
        $address = User::factory()->create()->addresses()->create([
            'recipient_name' => 'Test',
            'phone' => '+86000000000',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address_line_1' => 'Test address',
        ]);
        DeliveryRateCard::query()->create([
            'country_id' => $country->id,
            'city_id' => $city->id,
            'currency_code' => 'CNY',
            'base_fee' => 15,
            'per_km_fee' => 3,
            'minimum_fee' => 10,
            'free_shipping_over' => 300,
            'is_active' => true,
        ]);

        $quote = app(DeliveryPricingService::class)->quote($address, 'CNY', 300);

        $this->assertSame(0.0, $quote['fee']);
    }
}

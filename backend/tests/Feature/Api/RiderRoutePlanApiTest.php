<?php

namespace Tests\Feature\Api;

use App\Models\DeliveryAssignment;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RiderRoutePlanApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_rider_receives_road_network_multi_stop_plan_when_provider_is_configured(): void
    {
        config(['services.routing.base_url' => 'https://routing.example.test']);
        Http::fake([
            'routing.example.test/table/v1/driving/*' => Http::response([
                'code' => 'Ok',
                'distances' => [[0, 1000, 5000], [1000, 0, 4000], [5000, 4000, 0]],
                'durations' => [[0, 120, 600], [120, 0, 480], [600, 480, 0]],
            ]),
        ]);

        [$rider, $orders] = $this->makeRiderWithOrders();
        $response = $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/route-plan');

        $response->assertOk()
            ->assertJsonPath('method', 'road_network')
            ->assertJsonPath('stops.0.order_id', $orders[0]->id)
            ->assertJsonPath('stops.1.order_id', $orders[1]->id)
            ->assertJsonPath('total_distance_km', 5)
            ->assertJsonPath('estimated_duration_minutes', 10);
    }

    public function test_rider_route_plan_falls_back_to_labelled_straight_line_estimate(): void
    {
        config(['services.routing.base_url' => null]);
        [$rider] = $this->makeRiderWithOrders();

        $this->actingAs($rider, 'sanctum')
            ->getJson('/api/v1/rider/route-plan')
            ->assertOk()
            ->assertJsonPath('method', 'straight_line_estimate')
            ->assertJsonPath('estimated_duration_minutes', null)
            ->assertJsonPath('note', 'Approximate straight-line GPS distance only. This is not a road or traffic route.');
    }

    private function makeRiderWithOrders(): array
    {
        $rider = User::factory()->create();
        $role = Role::query()->create([
            'name' => 'Rider', 'code' => 'rider', 'guard_name' => 'web',
        ]);
        $rider->roles()->attach($role->id, ['assigned_at' => now()]);
        $rider->riderProfile()->create([
            'approval_status' => 'approved',
            'availability_status' => 'busy',
            'location_sharing_enabled' => true,
            'latitude' => 31.5200,
            'longitude' => 74.3500,
            'location_updated_at' => now(),
        ]);

        $orders = [];
        foreach ([[31.5210, 74.3510], [31.5300, 74.3600]] as $index => [$latitude, $longitude]) {
            $order = Order::query()->create([
                'order_number' => 'CH-ROUTE-'.$index,
                'user_id' => User::factory()->create()->id,
                'status' => 'shipped',
                'payment_status' => 'unpaid',
                'payment_method' => 'cod',
                'currency_code' => 'PKR',
                'subtotal' => 100,
                'shipping_total' => 0,
                'tax_total' => 0,
                'grand_total' => 100,
                'shipping_address' => ['latitude' => $latitude, 'longitude' => $longitude],
            ]);
            $orders[] = $order;
            DeliveryAssignment::query()->create([
                'order_id' => $order->id,
                'rider_id' => $rider->id,
                'tracking_code' => 'CHROUTE'.$index,
                'status' => 'in_transit',
                'assigned_at' => now(),
            ]);
        }

        return [$rider, $orders];
    }
}

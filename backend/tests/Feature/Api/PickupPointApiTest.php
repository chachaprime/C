<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PickupPointApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $code, string $name): User
    {
        $role = Role::query()->firstOrCreate(['code' => $code], ['name' => $name, 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        return $user;
    }

    private function point(User $manager, string $code): int
    {
        return DB::table('pickup_points')->insertGetId([
            'code' => $code, 'name' => 'Pickup '.$code, 'provider_code' => 'chacha',
            'address' => 'Main Street '.$code, 'manager_user_id' => $manager->id,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function order(User $customer, string $number): int
    {
        return DB::table('orders')->insertGetId([
            'order_number' => $number, 'user_id' => $customer->id,
            'status' => 'pending', 'payment_status' => 'unpaid', 'payment_method' => 'cod',
            'currency_code' => 'PKR', 'subtotal' => 100, 'shipping_total' => 0,
            'tax_total' => 0, 'grand_total' => 100,
            'shipping_address' => json_encode(['city_id' => 1, 'city' => 'Test City']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function parcel(int $orderId, int $pointId, string $code, string $status = 'in_transit'): int
    {
        return DB::table('pickup_parcels')->insertGetId([
            'order_id' => $orderId, 'pickup_point_id' => $pointId,
            'tracking_code' => 'CP'.strtoupper(substr(sha1($code), 0, 10)),
            'pickup_code_hash' => Hash::make($code),
            'pickup_code_encrypted' => Crypt::encryptString($code),
            'pickup_code_last4' => substr($code, -4),
            'status' => $status, 'expires_at' => now()->addDays(7),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_pickup_manager_only_sees_parcels_at_assigned_locations(): void
    {
        $manager = $this->userWithRole('pickup_point_manager', 'Pickup Point Manager');
        $otherManager = $this->userWithRole('pickup_point_manager', 'Pickup Point Manager');
        $customer = User::factory()->create();
        $ownPoint = $this->point($manager, 'OWN-POINT');
        $otherPoint = $this->point($otherManager, 'OTHER-POINT');
        $ownOrder = $this->order($customer, 'PICKUP-OWN-001');
        $otherOrder = $this->order($customer, 'PICKUP-OTHER-001');
        $ownParcel = $this->parcel($ownOrder, $ownPoint, '123456');
        $this->parcel($otherOrder, $otherPoint, '654321');

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/pickup/parcels')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $ownParcel)
            ->assertJsonPath('data.data.0.pickup_point_code', 'OWN-POINT');
    }

    public function test_pickup_manager_can_receive_and_release_parcel_only_with_valid_customer_code(): void
    {
        $manager = $this->userWithRole('pickup_point_manager', 'Pickup Point Manager');
        $customer = User::factory()->create();
        $point = $this->point($manager, 'COLLECT-POINT');
        $order = $this->order($customer, 'PICKUP-COLLECT-001');
        $parcel = $this->parcel($order, $point, '482951');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/pickup/parcels/'.$parcel.'/arrived')
            ->assertOk()
            ->assertJsonPath('parcel.status', 'ready_for_pickup');

        $this->postJson('/api/v1/pickup/parcels/'.$parcel.'/collect', ['pickup_code' => '111111'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('pickup_parcels', ['id' => $parcel, 'status' => 'ready_for_pickup']);

        $this->postJson('/api/v1/pickup/parcels/'.$parcel.'/collect', ['pickup_code' => '482951'])
            ->assertOk()
            ->assertJsonPath('parcel.status', 'collected');

        $this->assertDatabaseHas('orders', ['id' => $order, 'status' => 'delivered']);
        $this->assertDatabaseHas('pickup_parcels', ['id' => $parcel, 'status' => 'collected', 'collected_by' => $manager->id]);
    }

    public function test_pickup_manager_cannot_receive_parcel_from_another_location(): void
    {
        $manager = $this->userWithRole('pickup_point_manager', 'Pickup Point Manager');
        $otherManager = $this->userWithRole('pickup_point_manager', 'Pickup Point Manager');
        $customer = User::factory()->create();
        $point = $this->point($otherManager, 'OTHER-MANAGER-POINT');
        $order = $this->order($customer, 'PICKUP-OTHER-MANAGER-001');
        $parcel = $this->parcel($order, $point, '482952');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/pickup/parcels/'.$parcel.'/arrived')
            ->assertForbidden();

        $this->assertDatabaseHas('pickup_parcels', ['id' => $parcel, 'status' => 'in_transit']);
    }

    public function test_pickup_manager_cannot_create_or_administer_pickup_locations(): void
    {
        $manager = $this->userWithRole('pickup_point_manager', 'Pickup Point Manager');

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/pickup/points', [
                'code' => 'UNAUTHORIZED-POINT',
                'name' => 'Unauthorized Point',
                'provider_code' => 'chacha',
                'address' => 'Test Street',
            ])->assertForbidden();

        $this->assertDatabaseMissing('pickup_points', ['code' => 'UNAUTHORIZED-POINT']);
    }
}

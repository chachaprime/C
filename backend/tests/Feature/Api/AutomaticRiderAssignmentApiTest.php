<?php

namespace Tests\Feature\Api;

use App\Models\DeliveryAssignment;
use App\Models\City;
use App\Models\Country;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AutomaticRiderAssignmentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_nearest_approved_available_rider_with_fresh_gps_is_assigned(): void
    {
        $admin = User::factory()->create();
        $logisticsRole = Role::query()->create([
            'name' => 'Logistics Manager', 'code' => 'logistics_manager', 'guard_name' => 'web',
        ]);
        $permission = Permission::query()->create([
            'name' => 'Assign deliveries', 'code' => 'delivery.assign', 'module' => 'logistics',
        ]);
        $logisticsRole->permissions()->attach($permission->id);
        $admin->roles()->attach($logisticsRole->id, ['assigned_at' => now()]);

        $riderRole = Role::query()->create([
            'name' => 'Rider', 'code' => 'rider', 'guard_name' => 'web',
        ]);
        $near = User::factory()->create(['name' => 'Near Rider']);
        $far = User::factory()->create(['name' => 'Far Rider']);
        foreach ([$near, $far] as $rider) {
            $rider->roles()->attach($riderRole->id, ['assigned_at' => now()]);
        }
        $country = Country::query()->create([
            'code' => 'PK', 'name' => 'Pakistan', 'currency_code' => 'PKR', 'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $country->id, 'name' => 'Lahore', 'slug' => 'lahore', 'is_active' => true,
        ]);
                $near->riderProfile()->create([
            'approval_status' => 'approved', 'availability_status' => 'available',
            'location_sharing_enabled' => true, 'latitude' => 31.5205, 'longitude' => 74.3587,
            'location_updated_at' => now(),
        ]);
        $far->riderProfile()->create([
            'approval_status' => 'approved', 'availability_status' => 'available',
            'location_sharing_enabled' => true, 'latitude' => 31.6000, 'longitude' => 74.4000,
            'location_updated_at' => now(),
        ]);
        $near->riderProfile->cities()->attach($city->id);
        $far->riderProfile->cities()->attach($city->id);

        $order = Order::query()->create([
            'order_number' => 'CH-TEST-AUTO-1',
            'user_id' => User::factory()->create()->id,
            'status' => 'processing',
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'currency_code' => 'PKR',
            'subtotal' => 500,
            'shipping_total' => 50,
            'tax_total' => 0,
            'grand_total' => 550,
            'shipping_address' => ['latitude' => 31.5204, 'longitude' => 74.3587, 'city_id' => $city->id],
        ]);
        $order->items()->create([
            'product_name' => 'Test parcel',
            'quantity' => 1,
            'unit_price' => 500,
            'line_total' => 500,
            'fulfillment_status' => 'ready_to_ship',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/orders/'.$order->id.'/auto-delivery-assignment')
            ->assertCreated()
            ->assertJsonPath('rider_id', $near->id);

        $this->assertDatabaseHas('delivery_assignments', [
            'order_id' => $order->id,
            'rider_id' => $near->id,
            'status' => 'assigned',
        ]);
        $this->assertSame('busy', $near->riderProfile()->firstOrFail()->availability_status);
    }

    public function test_automatic_assignment_rejects_order_without_delivery_coordinates(): void
    {
        $admin = User::factory()->create();
        $logisticsRole = Role::query()->create([
            'name' => 'Logistics Manager', 'code' => 'logistics_manager', 'guard_name' => 'web',
        ]);
        $permission = Permission::query()->create([
            'name' => 'Assign deliveries', 'code' => 'delivery.assign', 'module' => 'logistics',
        ]);
        $logisticsRole->permissions()->attach($permission->id);
        $admin->roles()->attach($logisticsRole->id, ['assigned_at' => now()]);
        $order = Order::query()->create([
            'order_number' => 'CH-TEST-AUTO-2',
            'user_id' => User::factory()->create()->id,
            'status' => 'processing',
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'currency_code' => 'PKR',
            'subtotal' => 500,
            'shipping_total' => 0,
            'tax_total' => 0,
            'grand_total' => 500,
            'shipping_address' => ['city' => 'Lahore'],
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/orders/'.$order->id.'/auto-delivery-assignment')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');
    }
    public function test_marketplace_delivery_proof_creates_rider_earning_from_active_currency_rule(): void
    {
        $riderRole = Role::query()->firstOrCreate(['code' => 'rider'], [
            'name' => 'Rider', 'guard_name' => 'web',
        ]);
        $rider = User::factory()->create();
        $rider->roles()->attach($riderRole->id, ['assigned_at' => now()]);
        $rider->riderProfile()->create([
            'approval_status' => 'approved', 'availability_status' => 'busy',
        ]);

        $customer = User::factory()->create();
        $order = Order::query()->create([
            'order_number' => 'CH-RIDER-EARN-001',
            'user_id' => $customer->id,
            'status' => 'shipped',
            'payment_status' => 'paid',
            'payment_method' => 'card',
            'currency_code' => 'PKR',
            'subtotal' => 1000,
            'shipping_total' => 100,
            'tax_total' => 0,
            'grand_total' => 1100,
            'shipping_address' => ['address_line_1' => 'Test delivery address'],
        ]);
        $order->items()->create([
            'product_name' => 'Rider earning test parcel',
            'quantity' => 1,
            'unit_price' => 1000,
            'line_total' => 1000,
            'fulfillment_status' => 'shipped',
        ]);
        $assignment = DeliveryAssignment::query()->create([
            'order_id' => $order->id,
            'rider_id' => $rider->id,
            'tracking_code' => 'CH-EARN-TEST-001',
            'status' => 'in_transit',
            'assigned_at' => now()->subMinutes(20),
            'picked_up_at' => now()->subMinutes(15),
        ]);
        DB::table('rider_commission_rules')->insert([
            'delivery_type' => 'marketplace', 'currency_code' => 'PKR',
            'commission_amount_minor' => 750, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Storage::fake('public');

        $response = $this->actingAs($rider, 'sanctum')->post('/api/v1/rider/deliveries/'.$assignment->id.'/proof', [
            'proof_photo' => UploadedFile::fake()->image('marketplace-proof.jpg'),
            'delivery_note' => 'Parcel handed to customer at delivery address.',
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertDatabaseHas('rider_earning_entries', [
            'rider_id' => $rider->id,
            'delivery_assignment_id' => $assignment->id,
            'delivery_type' => 'marketplace',
            'amount_minor' => 750,
            'currency_code' => 'PKR',
            'status' => 'available',
        ]);
        $this->assertSame(1, DB::table('rider_earning_entries')->where('delivery_assignment_id', $assignment->id)->count());
        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/earnings')
            ->assertOk()
            ->assertJsonPath('totals.0.available_minor', 750)
            ->assertJsonPath('entries.data.0.delivery_type', 'marketplace');
    }

}

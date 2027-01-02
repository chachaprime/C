<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DistributorSalesDeliveryApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $now = now();
        $managerRole = Role::query()->create(['name' => 'Distributor Dispatcher', 'code' => 'distributor-dispatcher']);
        $riderRole = Role::query()->create(['name' => 'Rider', 'code' => 'rider']);
        foreach ([['shipments.view', 'View shipments'], ['shipments.manage', 'Manage shipments']] as [$code, $name]) {
            $permission = DB::table('permissions')->insertGetId([
                'name' => $name, 'code' => $code, 'module' => 'logistics', 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('role_permissions')->insert(['role_id' => $managerRole->id, 'permission_id' => $permission]);
        }
        $business = DB::table('businesses')->insertGetId([
            'name' => 'Delivery Distributor', 'slug' => 'delivery-distributor-'.uniqid(),
            'business_type' => 'distributor', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $manager = User::factory()->create();
        DB::table('business_members')->insert([
            'business_id' => $business, 'user_id' => $manager->id, 'role_id' => $managerRole->id,
            'status' => 'active', 'joined_at' => $now,
        ]);
        $rider = User::factory()->create();
        DB::table('user_roles')->insert(['user_id' => $rider->id, 'role_id' => $riderRole->id, 'assigned_at' => $now]);
        $profile = DB::table('rider_profiles')->insertGetId([
            'user_id' => $rider->id, 'approval_status' => 'approved',
            'availability_status' => 'available', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $country = DB::table('countries')->insertGetId([
            'code' => 'CN', 'name' => 'China', 'currency_code' => 'CNY',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $city = DB::table('cities')->insertGetId([
            'country_id' => $country, 'name' => 'Yiwu', 'slug' => 'yiwu',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('rider_city_coverage')->insert([
            'rider_profile_id' => $profile, 'city_id' => $city, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $retailerBusiness = DB::table('businesses')->insertGetId([
            'name' => 'Delivery Retailer', 'slug' => 'delivery-retailer-'.uniqid(),
            'business_type' => 'seller', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $territory = DB::table('distributor_territories')->insertGetId([
            'business_id' => $business, 'country_id' => $country, 'city_id' => $city,
            'territory_name' => 'Yiwu Delivery Area', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $retailerLink = DB::table('distributor_retailers')->insertGetId([
            'distributor_business_id' => $business, 'retailer_business_id' => $retailerBusiness,
            'territory_id' => $territory, 'status' => 'active', 'credit_currency' => 'CNY',
            'payment_terms' => 'prepaid', 'created_by' => $manager->id,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $warehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $business, 'name' => 'Delivery Warehouse', 'code' => 'DELIVERY-WH',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $order = DB::table('distributor_sales_orders')->insertGetId([
            'distributor_business_id' => $business, 'retailer_link_id' => $retailerLink,
            'warehouse_id' => $warehouse, 'order_number' => 'DSO-DELIVERY-001',
            'currency_code' => 'CNY', 'payment_type' => 'prepaid',
            'payment_status' => 'manual_confirmed', 'status' => 'dispatched',
            'subtotal_minor' => 10000, 'total_minor' => 10000,
            'created_by' => $manager->id, 'dispatched_by' => $manager->id,
            'dispatched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return compact('manager', 'rider', 'business', 'city', 'order');
    }

    public function test_distributor_assigns_only_approved_city_covered_available_rider_and_rider_tracks_delivery(): void
    {
        $f = $this->fixture();
        DB::table('rider_commission_rules')->insert([
            'delivery_type' => 'distributor', 'currency_code' => 'CNY',
            'commission_amount_minor' => 1200, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-deliveries';

        $assigned = $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/orders/'.$f['order'].'/assign', [
            'rider_id' => $f['rider']->id, 'delivery_note' => 'Retailer receiving bay at rear entrance.',
        ])->assertCreated()->assertJsonPath('delivery.status', 'assigned');

        $deliveryId = $assigned->json('delivery.id');
        $trackingCode = $assigned->json('delivery.tracking_code');
        $this->assertDatabaseHas('rider_profiles', ['user_id' => $f['rider']->id, 'availability_status' => 'busy']);

        $this->actingAs($f['rider'], 'sanctum')->patchJson('/api/v1/rider/distributor-deliveries/'.$deliveryId.'/status', [
            'status' => 'picked_up', 'note' => 'Goods collected from distributor warehouse.',
        ])->assertOk();
        $this->actingAs($f['rider'], 'sanctum')->patchJson('/api/v1/rider/distributor-deliveries/'.$deliveryId.'/status', [
            'status' => 'in_transit', 'note' => 'Delivery vehicle departed for retailer.',
        ])->assertOk();
        $this->actingAs($f['rider'], 'sanctum')->patchJson('/api/v1/rider/distributor-deliveries/'.$deliveryId.'/status', [
            'status' => 'delivered', 'note' => 'Cannot bypass required proof of delivery.',
        ])->assertStatus(422);

        Storage::fake('public');
        $proofResponse = $this->actingAs($f['rider'], 'sanctum')->post('/api/v1/rider/distributor-deliveries/'.$deliveryId.'/proof', [
            'proof_photo' => UploadedFile::fake()->image('delivery-proof.jpg'),
            'recipient_signature' => UploadedFile::fake()->image('recipient-signature.png'),
            'recipient_name' => 'Retailer Manager',
            'recipient_phone' => '+86 13800000000',
            'proof_note' => 'Retailer manager confirmed receipt of all goods.',
            'latitude' => 29.3068,
            'longitude' => 120.0751,
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('delivery.status', 'delivered')
            ->assertJsonPath('delivery.recipient_name', 'Retailer Manager')
            ->assertJsonPath('delivery.proof_note', 'Retailer manager confirmed receipt of all goods.');

        $this->assertDatabaseHas('distributor_sales_deliveries', ['id' => $deliveryId, 'status' => 'delivered']);
        $this->assertDatabaseHas('distributor_sales_deliveries', [
            'id' => $deliveryId,
            'recipient_name' => 'Retailer Manager',
            'recipient_phone' => '+86 13800000000',
            'proof_latitude' => 29.3068,
            'proof_longitude' => 120.0751,
        ]);
        Storage::disk('public')->assertExists($proofResponse->json('delivery.proof_photo_path'));
        Storage::disk('public')->assertExists($proofResponse->json('delivery.recipient_signature_path'));

        $this->assertDatabaseHas('distributor_sales_delivery_events', ['delivery_id' => $deliveryId, 'from_status' => 'in_transit', 'to_status' => 'delivered']);
        $this->assertDatabaseHas('rider_profiles', ['user_id' => $f['rider']->id, 'availability_status' => 'available']);
        $this->assertDatabaseHas('rider_earning_entries', [
            'rider_id' => $f['rider']->id,
            'distributor_sales_delivery_id' => $deliveryId,
            'delivery_type' => 'distributor',
            'entry_type' => 'credit',
            'status' => 'available',
            'amount_minor' => 1200,
            'currency_code' => 'CNY',
        ]);
        $this->actingAs($f['rider'], 'sanctum')->getJson('/api/v1/rider/earnings')
            ->assertOk()
            ->assertJsonPath('totals.0.currency_code', 'CNY')
            ->assertJsonPath('totals.0.available_minor', 1200)
            ->assertJsonPath('totals.0.lifetime_minor', 1200)
            ->assertJsonPath('entries.data.0.delivery_type', 'distributor');

        $this->getJson('/api/v1/track/'.$trackingCode)
            ->assertOk()
            ->assertJsonPath('tracking_code', $trackingCode)
            ->assertJsonPath('status', 'delivered')
            ->assertJsonPath('events.3.status', 'delivered')
            ->assertJsonPath('events.3.note', 'Delivery proof recorded.')
            ->assertJsonPath('proof_received', true)
            ->assertJsonMissingPath('proof_note');
    }

    public function test_non_member_cannot_assign_distributor_delivery_or_read_rider_delivery_queue(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-deliveries';
        $outsider = User::factory()->create();

        $this->actingAs($outsider, 'sanctum')->getJson($base)->assertNotFound();
        $this->actingAs($outsider, 'sanctum')->postJson($base.'/orders/'.$f['order'].'/assign', [
            'rider_id' => $f['rider']->id,
        ])->assertNotFound();

        $this->assertDatabaseCount('distributor_sales_deliveries', 0);
    }

    public function test_delivery_assignment_is_unique_and_other_users_cannot_update_rider_delivery(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-deliveries';
        $assigned = $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/orders/'.$f['order'].'/assign', [
            'rider_id' => $f['rider']->id,
        ])->assertCreated();
        $deliveryId = $assigned->json('delivery.id');

        $this->postJson($base.'/orders/'.$f['order'].'/assign', ['rider_id' => $f['rider']->id])->assertStatus(409);
        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')->patchJson('/api/v1/rider/distributor-deliveries/'.$deliveryId.'/status', [
            'status' => 'picked_up', 'note' => 'Unauthorized status change attempt.',
        ])->assertNotFound();
    }
}

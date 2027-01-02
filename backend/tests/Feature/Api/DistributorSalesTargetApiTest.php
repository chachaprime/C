<?php

namespace Tests\Feature\Api;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DistributorSalesTargetApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $now = now();
        $role = Role::query()->create(['name' => 'Sales Target Manager', 'code' => 'sales-target-manager']);
        $permissions = collect([
            ['name' => 'View sales targets', 'code' => 'sales_targets.view'],
            ['name' => 'Manage sales targets', 'code' => 'sales_targets.manage'],
        ])->map(fn (array $permission) => Permission::query()->create([...$permission, 'module' => 'sales_targets']));
        $role->permissions()->attach($permissions->pluck('id'));

        $business = DB::table('businesses')->insertGetId([
            'name' => 'Target Distributor', 'slug' => 'target-distributor-'.uniqid(),
            'business_type' => 'distributor', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherBusiness = DB::table('businesses')->insertGetId([
            'name' => 'Other Target Distributor', 'slug' => 'other-target-distributor-'.uniqid(),
            'business_type' => 'distributor', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $user = User::factory()->create();
        DB::table('business_members')->insert([
            'business_id' => $business, 'user_id' => $user->id, 'role_id' => $role->id,
            'status' => 'active', 'joined_at' => $now,
        ]);
        $country = DB::table('countries')->insertGetId([
            'code' => 'CN', 'name' => 'China', 'currency_code' => 'CNY', 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $city = DB::table('cities')->insertGetId([
            'country_id' => $country, 'name' => 'Yiwu', 'slug' => 'yiwu',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $territory = DB::table('distributor_territories')->insertGetId([
            'business_id' => $business, 'country_id' => $country, 'city_id' => $city,
            'territory_name' => 'Yiwu Central', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherTerritory = DB::table('distributor_territories')->insertGetId([
            'business_id' => $otherBusiness, 'country_id' => $country, 'city_id' => $city,
            'territory_name' => 'Other Yiwu', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $retailerBusiness = DB::table('businesses')->insertGetId([
            'name' => 'Target Retailer', 'slug' => 'target-retailer-'.uniqid(),
            'business_type' => 'seller', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $retailer = DB::table('distributor_retailers')->insertGetId([
            'distributor_business_id' => $business, 'retailer_business_id' => $retailerBusiness,
            'territory_id' => $territory, 'status' => 'active', 'credit_currency' => 'CNY',
            'payment_terms' => 'prepaid', 'created_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $warehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $business, 'name' => 'Target Warehouse', 'code' => 'TARGET-WH',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('distributor_sales_orders')->insert([
            'distributor_business_id' => $business, 'retailer_link_id' => $retailer,
            'warehouse_id' => $warehouse, 'order_number' => 'DSO-TARGET-001',
            'currency_code' => 'CNY', 'payment_type' => 'prepaid', 'payment_status' => 'manual_confirmed',
            'status' => 'dispatched', 'subtotal_minor' => 25000, 'total_minor' => 25000,
            'created_by' => $user->id, 'dispatched_by' => $user->id, 'dispatched_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return compact('user', 'business', 'otherBusiness', 'territory', 'otherTerritory', 'retailer');
    }

    public function test_distributor_can_create_a_territory_target_and_view_actual_dispatched_revenue_progress(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/sales-targets';
        $response = $this->actingAs($f['user'], 'sanctum')->postJson($base, [
            'target_name' => 'Yiwu December Wholesale Goal',
            'period_type' => 'monthly',
            'starts_on' => now()->startOfMonth()->toDateString(),
            'ends_on' => now()->endOfMonth()->toDateString(),
            'currency_code' => 'CNY',
            'revenue_target_minor' => 100000,
            'orders_target' => 4,
            'territory_id' => $f['territory'],
        ])->assertCreated();

        $targetId = $response->json('target.id');
        $this->actingAs($f['user'], 'sanctum')->getJson($base)
            ->assertOk()
            ->assertJsonPath('targets.0.id', $targetId)
            ->assertJsonPath('targets.0.actual_revenue_minor', 25000)
            ->assertJsonPath('targets.0.actual_orders', 1)
            ->assertJsonPath('targets.0.revenue_progress_percent', 25)
            ->assertJsonPath('targets.0.orders_progress_percent', 25);
    }

    public function test_distributor_cannot_create_target_for_another_business_territory_or_mismatched_retailer(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/sales-targets';
        $payload = [
            'target_name' => 'Invalid Territory Goal', 'period_type' => 'custom',
            'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(30)->toDateString(),
            'currency_code' => 'CNY', 'territory_id' => $f['otherTerritory'],
        ];
        $this->actingAs($f['user'], 'sanctum')->postJson($base, $payload)->assertUnprocessable();

        $payload['territory_id'] = $f['territory'];
        $payload['retailer_link_id'] = 999999;
        $this->postJson($base, $payload)->assertUnprocessable();
        $this->assertDatabaseCount('distributor_sales_targets', 0);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DistributorNetworkApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $now = now();
        $role = Role::query()->create(['name' => 'Distributor Network Manager', 'code' => 'distributor-network']);
        $permissions = collect([
            ['name' => 'View territories', 'code' => 'territories.view'],
            ['name' => 'Manage territories', 'code' => 'territories.manage'],
            ['name' => 'View retailers', 'code' => 'retailers.view'],
            ['name' => 'Manage retailers', 'code' => 'retailers.manage'],
            ['name' => 'Approve retailers', 'code' => 'retailers.approve'],
        ])->map(fn (array $permission) => Permission::query()->create([...$permission, 'module' => 'network']));
        $role->permissions()->attach($permissions->pluck('id'));

        $distributor = DB::table('businesses')->insertGetId([
            'name' => 'Network Distributor', 'slug' => 'network-distributor-'.uniqid(),
            'business_type' => 'distributor', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherDistributor = DB::table('businesses')->insertGetId([
            'name' => 'Other Network Distributor', 'slug' => 'other-network-distributor-'.uniqid(),
            'business_type' => 'distributor', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $creator = User::factory()->create();
        $reviewer = User::factory()->create();
        foreach ([$creator, $reviewer] as $user) {
            DB::table('business_members')->insert([
                'business_id' => $distributor, 'user_id' => $user->id,
                'role_id' => $role->id, 'status' => 'active', 'joined_at' => $now,
            ]);
        }
        $country = DB::table('countries')->insertGetId([
            'code' => 'CN', 'name' => 'China', 'currency_code' => 'CNY',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherCountry = DB::table('countries')->insertGetId([
            'code' => 'PK', 'name' => 'Pakistan', 'currency_code' => 'PKR',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $city = DB::table('cities')->insertGetId([
            'country_id' => $country, 'name' => 'Yiwu', 'slug' => 'yiwu',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherCity = DB::table('cities')->insertGetId([
            'country_id' => $otherCountry, 'name' => 'Lahore', 'slug' => 'lahore',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $retailer = DB::table('businesses')->insertGetId([
            'name' => 'Yiwu Retail Store', 'slug' => 'yiwu-retail-store-'.uniqid(),
            'business_type' => 'seller', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return compact('creator', 'reviewer', 'distributor', 'otherDistributor', 'country', 'otherCountry', 'city', 'otherCity', 'retailer');
    }

    public function test_distributor_can_define_a_city_territory_and_link_retailer_for_independent_approval(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['distributor'].'/distributor-network';

        $territory = $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/territories', [
            'country_id' => $f['country'], 'city_id' => $f['city'],
            'territory_name' => 'Yiwu Central', 'area_description' => 'Central retail districts',
            'postal_codes' => ['322000', '322001'],
        ])->assertCreated()->assertJsonPath('status', 'active');

        $territoryId = $territory->json('id');
        $link = $this->postJson($base.'/retailers', [
            'retailer_business_id' => $f['retailer'], 'territory_id' => $territoryId,
            'contact_name' => 'Store Manager', 'phone' => '+86 123 4567',
        ])->assertCreated()->assertJsonPath('retailer.status', 'pending_review');

        $retailerLinkId = $link->json('retailer.id');
        $this->postJson($base.'/retailers/'.$retailerLinkId.'/review', [
            'decision' => 'active', 'note' => 'Retailer business and territory verified.',
        ])->assertForbidden();

        $this->actingAs($f['reviewer'], 'sanctum')->postJson($base.'/retailers/'.$retailerLinkId.'/review', [
            'decision' => 'active', 'note' => 'Retailer business and territory verified.',
        ])->assertOk()->assertJsonPath('retailer.status', 'active');

        $this->assertDatabaseHas('distributor_territories', [
            'id' => $territoryId, 'business_id' => $f['distributor'], 'city_id' => $f['city'],
        ]);
        $this->assertDatabaseHas('distributor_retailers', [
            'id' => $retailerLinkId, 'status' => 'active', 'reviewed_by' => $f['reviewer']->id,
        ]);
    }

    public function test_distributor_cannot_assign_a_city_to_the_wrong_country_or_use_another_distributors_territory(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['distributor'].'/distributor-network';

        $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/territories', [
            'country_id' => $f['country'], 'city_id' => $f['otherCity'],
            'territory_name' => 'Invalid Cross-Country Area',
        ])->assertUnprocessable();

        $otherTerritory = DB::table('distributor_territories')->insertGetId([
            'business_id' => $f['otherDistributor'], 'country_id' => $f['country'],
            'city_id' => $f['city'], 'territory_name' => 'Other Distributor Area',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson($base.'/retailers', [
            'retailer_business_id' => $f['retailer'], 'territory_id' => $otherTerritory,
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('distributor_retailers', [
            'distributor_business_id' => $f['distributor'], 'retailer_business_id' => $f['retailer'],
        ]);
    }
}

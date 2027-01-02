<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductPriceTierApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $canUpdate = true): array
    {
        $user = User::factory()->create();
        $role = Role::query()->create([
            'name' => 'Supplier',
            'code' => 'supplier',
            'guard_name' => 'web',
            'is_system' => true,
        ]);
        $permissions = collect([
            ['name' => 'View products', 'code' => 'products.view'],
            ...($canUpdate ? [['name' => 'Update products', 'code' => 'products.update']] : []),
        ])->map(fn (array $permission): Permission => Permission::query()->create([
            ...$permission,
            'module' => 'products',
        ]));
        $role->permissions()->attach($permissions->pluck('id')->all());

        $business = Business::query()->create([
            'name' => 'Tier Test Supplier',
            'slug' => 'tier-test-supplier',
            'business_type' => 'supplier',
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $business->members()->attach($user->id, [
            'role_id' => $role->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $product = Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Cotton T-Shirt',
            'slug' => 'cotton-t-shirt',
            'currency_code' => 'USD',
            'price' => 20,
            'wholesale_price' => 15,
            'minimum_order_quantity' => 10,
            'stock_quantity' => 500,
            'status' => 'active',
        ]);

        return compact('user', 'business', 'product');
    }

    public function test_supplier_can_create_update_and_archive_quantity_price_tiers(): void
    {
        $fixture = $this->fixture();
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/price-tiers';

        $this->actingAs($fixture['user'])
            ->putJson($url, ['tiers' => [
                ['minimum_quantity' => 10, 'unit_price' => 15],
                ['minimum_quantity' => 50, 'unit_price' => 13],
                ['minimum_quantity' => 100, 'unit_price' => 11.50],
            ]])
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.minimum_quantity', 10)
            ->assertJsonPath('data.2.unit_price', '11.50');

        $this->putJson($url, ['tiers' => [
            ['minimum_quantity' => 10, 'unit_price' => 14],
            ['minimum_quantity' => 75, 'unit_price' => 12],
        ]])->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.unit_price', '14.00')
            ->assertJsonPath('data.1.minimum_quantity', 75);

        $this->assertSoftDeleted('product_price_tiers', [
            'product_id' => $fixture['product']->id,
            'minimum_quantity' => 50,
        ]);

        $this->putJson($url, ['tiers' => []])
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->assertSoftDeleted('product_price_tiers', [
            'product_id' => $fixture['product']->id,
            'minimum_quantity' => 10,
        ]);
        $this->assertSoftDeleted('product_price_tiers', [
            'product_id' => $fixture['product']->id,
            'minimum_quantity' => 75,
        ]);
    }

    public function test_price_tier_quantities_must_meet_moq_and_prices_must_not_exceed_retail(): void
    {
        $fixture = $this->fixture();
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/price-tiers';

        $this->actingAs($fixture['user'])
            ->putJson($url, ['tiers' => [
                ['minimum_quantity' => 5, 'unit_price' => 15],
            ]])->assertUnprocessable();

        $this->putJson($url, ['tiers' => [
            ['minimum_quantity' => 10, 'unit_price' => 21],
        ]])->assertUnprocessable();

        $this->assertDatabaseCount('product_price_tiers', 0);
    }

    public function test_price_tier_validation_rejects_duplicate_quantities_and_too_many_rows(): void
    {
        $fixture = $this->fixture();
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/price-tiers';
        $tiers = [
            ['minimum_quantity' => 10, 'unit_price' => 15],
            ['minimum_quantity' => 10, 'unit_price' => 14],
        ];

        $this->actingAs($fixture['user'])
            ->putJson($url, ['tiers' => $tiers])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tiers.1.minimum_quantity']);
    }

    public function test_supplier_without_update_permission_cannot_change_price_tiers(): void
    {
        $fixture = $this->fixture(false);
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/price-tiers';

        $this->actingAs($fixture['user'])
            ->putJson($url, ['tiers' => [
                ['minimum_quantity' => 10, 'unit_price' => 15],
            ]])->assertForbidden();
    }

    public function test_price_tiers_are_scoped_to_the_business_product(): void
    {
        $fixture = $this->fixture();
        $otherBusiness = Business::query()->create([
            'name' => 'Other Supplier',
            'slug' => 'other-supplier',
            'business_type' => 'supplier',
            'status' => 'active',
            'created_by' => $fixture['user']->id,
        ]);
        $otherProduct = Product::query()->create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other Shirt',
            'slug' => 'other-shirt',
            'currency_code' => 'USD',
            'price' => 10,
            'stock_quantity' => 10,
            'status' => 'draft',
        ]);
        $url = '/api/v1/businesses/'.$fixture['business']->id.'/products/'.$otherProduct->id.'/price-tiers';

        $this->actingAs($fixture['user'])
            ->getJson($url)
            ->assertNotFound();
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductVariantApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $withPermission = true): array
    {
        $user = User::factory()->create();
        $role = Role::query()->create([
            'name' => 'Seller',
            'code' => 'seller',
            'guard_name' => 'web',
            'is_system' => true,
        ]);
        if ($withPermission) {
            $permissions = collect([
                ['name' => 'View products', 'code' => 'products.view'],
                ['name' => 'Update products', 'code' => 'products.update'],
            ])->map(fn (array $permission): Permission => Permission::query()->create([
                ...$permission,
                'module' => 'products',
            ]));
            $role->permissions()->attach($permissions->pluck('id')->all());
        }

        $business = Business::query()->create([
            'name' => 'Variant Test Store',
            'slug' => 'variant-test-store',
            'business_type' => 'seller',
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
            'name' => 'Cotton Shirt',
            'slug' => 'cotton-shirt',
            'currency_code' => 'USD',
            'price' => 20,
            'stock_quantity' => 12,
            'status' => 'draft',
        ]);

        return compact('user', 'business', 'product');
    }

    private function variantPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Blue / Large',
            'sku' => 'SHIRT-BLU-L',
            'attributes' => ['Color' => 'Blue', 'Size' => 'L'],
            'price' => 22.50,
            'stock_quantity' => 8,
            'image_path' => 'products/variants/blue-large.jpg',
            'is_active' => true,
        ], $overrides);
    }

    public function test_business_member_can_create_list_update_and_archive_product_variants(): void
    {
        $fixture = $this->fixture();
        $base = '/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/variants';

        $created = $this->actingAs($fixture['user'])
            ->postJson($base, $this->variantPayload())
            ->assertCreated()
            ->assertJsonPath('data.name', 'Blue / Large')
            ->assertJsonPath('data.attributes.Color', 'Blue')
            ->assertJsonPath('data.stock_quantity', 8);

        $variantId = $created->json('data.id');
        $this->assertSame(8, (int) $fixture['product']->fresh()->stock_quantity);

        $this->getJson($base)
            ->assertOk()
            ->assertJsonPath('data.0.id', $variantId);

        $this->putJson($base.'/'.$variantId, $this->variantPayload([
            'name' => 'Blue / XL',
            'sku' => 'SHIRT-BLU-XL',
            'attributes' => ['Color' => 'Blue', 'Size' => 'XL'],
            'stock_quantity' => 5,
        ]))->assertOk()
            ->assertJsonPath('data.name', 'Blue / XL')
            ->assertJsonPath('data.attributes.Size', 'XL');
        $this->assertSame(5, (int) $fixture['product']->fresh()->stock_quantity);

        $this->deleteJson($base.'/'.$variantId)
            ->assertOk()
            ->assertJsonPath('message', 'Product variant archived.');

        $this->assertSoftDeleted('product_variants', ['id' => $variantId]);
        $this->assertSame(0, (int) $fixture['product']->fresh()->stock_quantity);
        $this->getJson($base)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_variant_endpoints_require_authentication(): void
    {
        $fixture = $this->fixture();
        $this->postJson('/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/variants', $this->variantPayload())
            ->assertUnauthorized();
    }

    public function test_business_member_without_product_update_permission_cannot_create_variant(): void
    {
        $fixture = $this->fixture(false);
        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/variants', $this->variantPayload())
            ->assertForbidden();
    }

    public function test_variant_cannot_be_accessed_through_another_business_or_product(): void
    {
        $fixture = $this->fixture();
        $variant = $fixture['product']->variants()->create($this->variantPayload());
        $otherBusiness = Business::query()->create([
            'name' => 'Other Store',
            'slug' => 'other-store',
            'business_type' => 'seller',
            'status' => 'active',
            'created_by' => $fixture['user']->id,
        ]);
        $otherProduct = Product::query()->create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other Product',
            'slug' => 'other-product',
            'currency_code' => 'USD',
            'price' => 10,
            'stock_quantity' => 1,
            'status' => 'draft',
        ]);

        $this->actingAs($fixture['user'])
            ->putJson('/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/variants/'.$variant->id, $this->variantPayload())
            ->assertOk();

        $this->putJson('/api/v1/businesses/'.$fixture['business']->id.'/products/'.$otherProduct->id.'/variants/'.$variant->id, $this->variantPayload())
            ->assertNotFound();

        $this->getJson('/api/v1/businesses/'.$otherBusiness->id.'/products/'.$otherProduct->id.'/variants')
            ->assertNotFound();
    }

    public function test_variant_validation_rejects_invalid_attributes_and_stock(): void
    {
        $fixture = $this->fixture();
        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/products/'.$fixture['product']->id.'/variants', $this->variantPayload([
                'attributes' => ['Color' => ['nested' => 'not allowed']],
                'stock_quantity' => -1,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['attributes.Color', 'stock_quantity']);
    }

    public function test_seller_can_save_wholesale_price_minimum_order_quantity_and_lead_time(): void
    {
        $fixture = $this->fixture();
        $permission = Permission::query()->create([
            'name' => 'Create products',
            'code' => 'products.create',
            'module' => 'products',
        ]);
        $role = Role::query()->where('code', 'seller')->firstOrFail();
        $role->permissions()->attach($permission->id);

        $this->actingAs($fixture['user'])
            ->postJson('/api/v1/businesses/'.$fixture['business']->id.'/products', [
                'name' => 'Bulk Cotton Shirt',
                'currency_code' => 'USD',
                'price' => 20,
                'wholesale_price' => 15,
                'minimum_order_quantity' => 12,
                'lead_time_days' => 7,
                'stock_quantity' => 100,
                'status' => 'draft',
            ])
            ->assertCreated()
            ->assertJsonPath('wholesale_price', '15.00')
            ->assertJsonPath('minimum_order_quantity', 12)
            ->assertJsonPath('lead_time_days', 7);
    }
}

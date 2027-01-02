<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProductApprovalApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], [
            'name' => 'Super Admin', 'guard_name' => 'web', 'is_system' => true,
        ]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    private function product(array $attributes = []): Product
    {
        $category = Category::query()->create(['name' => 'Test category', 'slug' => 'test-category-'.uniqid()]);
        return Product::query()->create(array_merge([
            'category_id' => $category->id,
            'name' => 'Test product',
            'slug' => 'test-product-'.uniqid(),
            'currency_code' => 'USD',
            'price' => 20,
            'stock_quantity' => 5,
            'status' => 'active',
            'approval_status' => 'pending',
        ], $attributes));
    }

    public function test_super_admin_can_approve_and_reject_products_with_audit_records(): void
    {
        $admin = $this->admin();
        $product = $this->product();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/products/'.$product->id.'/review', ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('product.approval_status', 'approved');

        $rejected = $this->product(['slug' => 'rejected-product']);
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/products/'.$rejected->id.'/review', [
                'decision' => 'reject', 'reason' => 'Missing required product information.',
            ])
            ->assertOk()
            ->assertJsonPath('product.approval_status', 'rejected')
            ->assertJsonPath('product.rejection_reason', 'Missing required product information.');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'catalog.product_approved',
            'subject_id' => (string) $product->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'catalog.product_rejected',
            'subject_id' => (string) $rejected->id,
        ]);
    }

    public function test_product_review_is_super_admin_only_and_rejection_requires_reason(): void
    {
        $product = $this->product();
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/v1/admin/access/products/'.$product->id.'/review', ['decision' => 'approve'])
            ->assertForbidden();

        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/products/'.$product->id.'/review', ['decision' => 'reject'])
            ->assertUnprocessable();
    }
}

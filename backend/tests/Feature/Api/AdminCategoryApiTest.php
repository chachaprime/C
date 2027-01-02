<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCategoryApiTest extends TestCase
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

    public function test_super_admin_can_create_and_update_nested_categories(): void
    {
        $admin = $this->admin();
        $parent = Category::query()->create(['name' => 'Beauty', 'slug' => 'beauty']);
        $child = Category::query()->create(['name' => 'Makeup', 'slug' => 'makeup', 'parent_id' => $parent->id]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/categories', [
                'name' => 'Lipstick', 'slug' => 'lipstick', 'parent_id' => $child->id,
                'is_active' => true, 'sort_order' => 3,
            ])
            ->assertCreated()
            ->assertJsonPath('category.parent_id', $child->id);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/access/categories/'.$parent->id, [
                'name' => 'Beauty', 'slug' => 'beauty', 'parent_id' => $child->id,
            ])
            ->assertUnprocessable();
    }

    public function test_category_management_is_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/categories')
            ->assertForbidden();
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Coupon;
use App\Models\Role;
use App\Models\User;
use App\Services\CouponService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CouponApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], ['name' => 'Super Admin', 'guard_name' => 'web', 'is_system' => true]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    public function test_super_admin_can_create_and_list_coupon_campaigns(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/coupons', [
            'code' => 'WELCOME10',
            'name' => 'Welcome discount',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'minimum_subtotal' => 20,
            'usage_limit' => 100,
            'usage_limit_per_user' => 1,
            'is_active' => true,
        ])->assertCreated()->assertJsonPath('coupon.code', 'WELCOME10');

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/access/coupons')->assertOk()->assertJsonPath('data.0.code', 'WELCOME10');
    }

    public function test_coupon_service_applies_percentage_and_enforces_minimum_spend(): void
    {
        $user = User::factory()->create();
        Coupon::query()->create(['code' => 'SAVE10', 'name' => 'Ten percent', 'discount_type' => 'percentage', 'discount_value' => 10, 'minimum_subtotal' => 50, 'is_active' => true]);

        $result = app(CouponService::class)->calculate('save10', $user, 100, 'USD');
        $this->assertSame(10.0, $result['discount']);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(CouponService::class)->calculate('SAVE10', $user, 20, 'USD');
    }

    public function test_fixed_coupon_is_capped_at_subtotal(): void
    {
        $user = User::factory()->create();
        Coupon::query()->create(['code' => 'SAVE50', 'name' => 'Fixed discount', 'discount_type' => 'fixed', 'discount_value' => 50, 'currency_code' => 'USD', 'is_active' => true]);
        $result = app(CouponService::class)->calculate('SAVE50', $user, 30, 'USD');
        $this->assertSame(30.0, $result['discount']);
    }
}

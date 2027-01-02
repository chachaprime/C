<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminActivityAuditApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_login_is_recorded_and_visible_to_super_admin(): void
    {
        $user = User::factory()->create(['email' => 'login-audit@example.test']);
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'login-audit@example.test',
            'password' => 'password',
            'device_name' => 'audit-test-device',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'auth.login_succeeded',
            'ip_address' => '127.0.0.1',
        ]);

        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], [
            'name' => 'Super Admin', 'guard_name' => 'web', 'is_system' => true,
        ]);
        $admin = User::factory()->create();
        $admin->roles()->attach($role->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/activity-audit?action=auth.login_succeeded')
            ->assertOk()
            ->assertJsonPath('events.total', 1)
            ->assertJsonFragment(['user_email' => 'login-audit@example.test']);
    }

    public function test_activity_audit_feed_is_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/activity-audit')
            ->assertForbidden();
    }
}

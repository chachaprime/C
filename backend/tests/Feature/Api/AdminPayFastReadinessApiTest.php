<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPayFastReadinessApiTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], [
            'name' => 'Super Admin',
            'guard_name' => 'web',
            'is_system' => true,
        ]);

        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_super_admin_can_read_payfast_readiness_without_exposing_credentials(): void
    {
        config([
            'payfast.enabled' => true,
            'payfast.mode' => 'sandbox',
            'payfast.merchant_id' => 'sandbox-merchant-secret-id',
            'payfast.secured_key' => 'never-return-this-secured-key',
            'payfast.token_url' => 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/GetAccessToken',
            'payfast.checkout_url' => 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/PostTransaction',
            'payfast.success_url' => 'https://chacha.example.test/success',
            'payfast.failure_url' => 'https://chacha.example.test/failure',
            'payfast.callback_url' => 'https://chacha.example.test/callback',
        ]);

        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/access/payments/payfast/readiness');

        $response->assertOk()
            ->assertJsonPath('provider', 'PayFast Pakistan')
            ->assertJsonPath('mode', 'sandbox')
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('configuration_ready', true)
            ->assertJsonPath('sandbox_checkout_allowed', false)
            ->assertJsonPath('checks.token_endpoint_official_sandbox', true)
            ->assertJsonPath('checks.checkout_endpoint_official_sandbox', true)
            ->assertJsonPath('checks.callback_verification_documented', false)
            ->assertJsonPath('checks.transaction_inquiry_documented', false)
            ->assertJsonPath('checks.verified_callback_route_available', false)
            ->assertJsonPath('secrets_exposed', false);

        $this->assertStringNotContainsString('sandbox-merchant-secret-id', $response->getContent());
        $this->assertStringNotContainsString('never-return-this-secured-key', $response->getContent());
    }

    public function test_readiness_reports_missing_credentials_and_insecure_urls(): void
    {
        config([
            'payfast.mode' => 'sandbox',
            'payfast.merchant_id' => null,
            'payfast.secured_key' => null,
            'payfast.token_url' => 'http://insecure.example.test/token',
            'payfast.checkout_url' => 'https://sandbox.example.test/checkout',
            'payfast.success_url' => null,
            'payfast.failure_url' => null,
            'payfast.callback_url' => null,
        ]);

        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/access/payments/payfast/readiness');

        $response->assertOk()
            ->assertJsonPath('configuration_ready', false)
            ->assertJsonPath('checks.merchant_id_configured', false)
            ->assertJsonPath('checks.secured_key_configured', false)
            ->assertJsonPath('checks.token_endpoint_https', false)
            ->assertJsonPath('checks.token_endpoint_official_sandbox', false)
            ->assertJsonPath('checks.callback_url_https', false)
            ->assertJsonPath('sandbox_checkout_allowed', false);
    }


    public function test_readiness_rejects_https_endpoints_outside_the_documented_payfast_sandbox(): void
    {
        config([
            'payfast.mode' => 'sandbox',
            'payfast.merchant_id' => 'sandbox-merchant',
            'payfast.secured_key' => 'sandbox-key',
            'payfast.token_url' => 'https://attacker.example.test/collect',
            'payfast.checkout_url' => 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/PostTransaction',
            'payfast.success_url' => 'https://chacha.example.test/success',
            'payfast.failure_url' => 'https://chacha.example.test/failure',
            'payfast.callback_url' => 'https://chacha.example.test/callback',
        ]);

        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/access/payments/payfast/readiness');

        $response->assertOk()
            ->assertJsonPath('configuration_ready', false)
            ->assertJsonPath('checks.token_endpoint_https', true)
            ->assertJsonPath('checks.token_endpoint_official_sandbox', false)
            ->assertJsonPath('checks.checkout_endpoint_official_sandbox', true)
            ->assertJsonPath('sandbox_checkout_allowed', false);
    }

    public function test_payfast_readiness_is_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/payments/payfast/readiness')
            ->assertForbidden();
    }
}

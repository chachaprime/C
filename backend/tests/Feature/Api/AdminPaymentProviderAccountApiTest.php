<?php

namespace Tests\Feature\Api;

use App\Models\PaymentProviderAccount;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPaymentProviderAccountApiTest extends TestCase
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

    public function test_super_admin_can_register_provider_account_without_enabling_payments(): void
    {
        $response = $this->actingAs($this->admin(), 'sanctum')->postJson('/api/v1/admin/access/payment-provider-accounts', [
            'provider_code' => 'payfast_pk',
            'display_name' => 'PayFast Pakistan',
            'country_code' => 'PK',
            'environment' => 'sandbox',
            'merchant_account_ref' => 'chacha-pk-sandbox-01',
            'settlement_currency' => 'PKR',
            'presentment_currencies' => ['PKR'],
            'onboarding_status' => 'documentation_reviewed',
            'evidence_note' => 'Provider technical verification is still pending.',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.provider_code', 'payfast_pk')
            ->assertJsonPath('data.onboarding_status', 'documentation_reviewed')
            ->assertJsonPath('data.is_enabled', false);

        $this->assertDatabaseHas('payment_provider_accounts', [
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'chacha-pk-sandbox-01',
            'is_enabled' => false,
        ]);
    }

    public function test_registry_rejects_live_approval_and_secret_fields(): void
    {
        $this->actingAs($this->admin(), 'sanctum')->postJson('/api/v1/admin/access/payment-provider-accounts', [
            'provider_code' => 'alipay_cn',
            'display_name' => 'Alipay',
            'country_code' => 'CN',
            'environment' => 'sandbox',
            'merchant_account_ref' => 'chacha-cn-sandbox',
            'settlement_currency' => 'CNY',
            'presentment_currencies' => ['CNY'],
            'onboarding_status' => 'live_approved',
            'api_secret' => 'must-not-be-accepted',
        ])->assertUnprocessable()->assertJsonValidationErrors('onboarding_status');

        $this->assertDatabaseCount('payment_provider_accounts', 0);
    }

    public function test_non_admin_cannot_access_provider_account_registry(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/payment-provider-accounts')
            ->assertForbidden();
    }

    public function test_registry_filters_by_market_and_environment(): void
    {
        PaymentProviderAccount::query()->create([
            'provider_code' => 'payfast_pk', 'display_name' => 'PayFast',
            'country_code' => 'PK', 'environment' => 'sandbox',
            'merchant_account_ref' => 'pk-sandbox', 'settlement_currency' => 'PKR',
            'presentment_currencies' => ['PKR'], 'onboarding_status' => 'candidate',
            'is_enabled' => false,
        ]);
        PaymentProviderAccount::query()->create([
            'provider_code' => 'wechat_cn', 'display_name' => 'WeChat Pay',
            'country_code' => 'CN', 'environment' => 'sandbox',
            'merchant_account_ref' => 'cn-sandbox', 'settlement_currency' => 'CNY',
            'presentment_currencies' => ['CNY'], 'onboarding_status' => 'candidate',
            'is_enabled' => false,
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/payment-provider-accounts?country_code=PK&environment=sandbox')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.provider_code', 'payfast_pk');
    }
}

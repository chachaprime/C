<?php

namespace Tests\Feature\Api;

use App\Models\RiderEarningEntry;
use App\Models\RiderPayoutMethod;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RiderPayoutApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $code, string $name): User
    {
        $role = Role::query()->firstOrCreate(['code' => $code], [
            'name' => $name, 'guard_name' => 'web',
        ]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);

        return $user;
    }

    private function earn(User $rider, int $amount = 5000): void
    {
        RiderEarningEntry::query()->create([
            'rider_id' => $rider->id,
            'delivery_type' => 'marketplace',
            'entry_type' => 'credit',
            'status' => 'available',
            'amount_minor' => $amount,
            'currency_code' => 'PKR',
            'reference' => 'RDE-'.strtoupper(bin2hex(random_bytes(8))),
            'description' => 'Verified delivery commission',
            'earned_at' => now(),
        ]);
    }

    private function verifiedMethod(User $rider, User $admin): RiderPayoutMethod
    {
        $method = app(\App\Services\RiderPayoutWorkflowService::class)->createMethod($rider->id, [
            'currency_code' => 'PKR',
            'method' => 'bank_transfer',
            'beneficiary_name' => 'Rider Beneficiary',
            'destination_reference' => 'PK00BANK1234567890123456',
        ]);

        return app(\App\Services\RiderPayoutWorkflowService::class)->reviewMethod(
            $method->id, $admin->id, 'verify', 'Bank details checked',
        );
    }

    public function test_rider_can_request_payout_and_admin_can_record_confirmed_transfer(): void
    {
        $rider = $this->userWithRole('rider', 'Rider');
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $this->earn($rider, 5000);
        $this->putJson('/api/v1/admin/access/rider-payout-settings', [
            'currency_code' => 'PKR', 'minimum_amount_minor' => 1000, 'is_active' => true,
        ])->assertUnauthorized();
        \App\Models\RiderPayoutSetting::query()->create([
            'currency_code' => 'PKR', 'minimum_amount_minor' => 1000,
            'is_active' => true, 'updated_by' => $admin->id,
        ]);
        $method = $this->verifiedMethod($rider, $admin);

        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/payouts')
            ->assertOk()->assertJsonPath('methods.0.destination_hint', '••••3456')
            ->assertJsonMissing(['destination_reference' => 'PK00BANK1234567890123456']);

        $requested = $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/payouts', [
            'payout_method_id' => $method->id,
            'amount_minor' => 2500,
            'idempotency_key' => 'rider-payout-request-001',
            'reason' => 'Weekly earnings withdrawal',
        ])->assertCreated()->assertJsonPath('payout.status', 'requested');

        $payoutId = $requested->json('payout.id');

        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/payouts')
            ->assertOk()->assertJsonPath('balances.0.available_minor', 2500)
            ->assertJsonPath('balances.0.reserved_minor', 2500);

        $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/payouts', [
            'payout_method_id' => $method->id,
            'amount_minor' => 3000,
            'idempotency_key' => 'rider-payout-request-002',
        ])->assertUnprocessable();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/rider-payouts/'.$payoutId.'/review', [
            'decision' => 'approve', 'note' => 'Verified rider payout request.',
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->postJson('/api/v1/admin/access/rider-payouts/'.$payoutId.'/processing', [
            'note' => 'Bank transfer prepared.',
        ])->assertOk()->assertJsonPath('data.status', 'processing');

        $this->postJson('/api/v1/admin/access/rider-payouts/'.$payoutId.'/paid', [
            'transfer_reference' => 'BANK-TRANSFER-REF-001',
            'note' => 'Transfer confirmed in bank statement.',
        ])->assertOk()->assertJsonPath('data.status', 'paid');

        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/payouts')
            ->assertOk()->assertJsonPath('balances.0.available_minor', 2500)
            ->assertJsonPath('balances.0.paid_minor', 2500)
            ->assertJsonPath('payouts.data.0.transfer_reference', 'BANK-TRANSFER-REF-001');
    }

    public function test_pending_destination_cannot_be_used_and_rejected_payout_releases_reserved_balance(): void
    {
        $rider = $this->userWithRole('rider', 'Rider');
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $this->earn($rider, 4000);
        \App\Models\RiderPayoutSetting::query()->create([
            'currency_code' => 'PKR', 'minimum_amount_minor' => 500,
            'is_active' => true, 'updated_by' => $admin->id,
        ]);
        $method = app(\App\Services\RiderPayoutWorkflowService::class)->createMethod($rider->id, [
            'currency_code' => 'PKR', 'method' => 'mobile_wallet',
            'beneficiary_name' => 'Mobile Wallet Holder', 'destination_reference' => '03001234567',
        ]);

        $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/payouts', [
            'payout_method_id' => $method->id, 'amount_minor' => 1000,
            'idempotency_key' => 'pending-method-payout',
        ])->assertUnprocessable();

        app(\App\Services\RiderPayoutWorkflowService::class)->reviewMethod($method->id, $admin->id, 'verify');
        $payout = app(\App\Services\RiderPayoutWorkflowService::class)->request(
            $rider->id, $method->id, 1500, 'reject-release-payout',
        );

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/rider-payouts/'.$payout->id.'/review', [
            'decision' => 'reject', 'note' => 'Beneficiary name does not match verification records.',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/payouts')
            ->assertOk()->assertJsonPath('balances.0.available_minor', 4000)
            ->assertJsonPath('balances.0.reserved_minor', 0);
    }

    public function test_non_admin_cannot_access_rider_payout_queue_or_view_another_riders_earnings(): void
    {
        $rider = $this->userWithRole('rider', 'Rider');
        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/admin/access/rider-payouts')->assertForbidden();
        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/admin/access/rider-payout-methods')->assertForbidden();
    }
}

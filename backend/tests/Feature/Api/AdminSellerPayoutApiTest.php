<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Role;
use App\Models\SellerWalletAccount;
use App\Models\SellerWalletEntry;
use App\Models\User;
use App\Services\Payments\SellerPayoutRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminSellerPayoutApiTest extends TestCase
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

    private function payout(): int
    {
        $business = Business::query()->create([
            'name' => 'Admin Payout API Seller',
            'slug' => 'admin-payout-api-seller',
            'business_type' => 'seller',
            'status' => 'active',
        ]);
        $wallet = SellerWalletAccount::query()->create([
            'business_id' => $business->id,
            'currency_code' => 'PKR',
            'status' => 'active',
        ]);
        SellerWalletEntry::query()->create([
            'wallet_account_id' => $wallet->id,
            'business_id' => $business->id,
            'entry_type' => 'sale_proceeds',
            'direction' => 'credit',
            'amount_minor' => 8000,
            'currency_code' => 'PKR',
            'source_type' => 'admin_api_funding',
            'source_id' => $wallet->id,
            'description' => 'API test funding',
            'posted_at' => now(),
        ]);

        return app(SellerPayoutRequestService::class)->request(
            $wallet->id, 5000, 'admin-api-payout-001', null, 'bank_transfer', 'vault-token-api'
        )->id;
    }

    public function test_super_admin_can_list_review_and_move_a_payout_to_processing(): void
    {
        $admin = $this->admin();
        $payoutId = $this->payout();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/seller-payouts?status=requested')
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/seller-payouts/'.$payoutId.'/review', [
                'decision' => 'approve',
                'note' => 'Seller destination verified',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/seller-payouts/'.$payoutId.'/processing', [
                'note' => 'Queued with payout provider',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
    }

    public function test_non_admin_cannot_access_the_payout_queue(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/seller-payouts')
            ->assertForbidden();
    }

    public function test_admin_cannot_approve_without_a_secure_destination_reference(): void
    {
        $admin = $this->admin();
        $business = Business::query()->create([
            'name' => 'Missing Destination Seller',
            'slug' => 'missing-destination-seller',
            'business_type' => 'seller',
            'status' => 'active',
        ]);
        $wallet = SellerWalletAccount::query()->create([
            'business_id' => $business->id,
            'currency_code' => 'PKR',
            'status' => 'active',
        ]);
        SellerWalletEntry::query()->create([
            'wallet_account_id' => $wallet->id,
            'business_id' => $business->id,
            'entry_type' => 'sale_proceeds',
            'direction' => 'credit',
            'amount_minor' => 8000,
            'currency_code' => 'PKR',
            'source_type' => 'missing_destination_funding',
            'source_id' => $wallet->id,
            'description' => 'Funding',
            'posted_at' => now(),
        ]);
        $payout = app(SellerPayoutRequestService::class)->request(
            $wallet->id, 5000, 'missing-destination-payout'
        );

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/seller-payouts/'.$payout->id.'/review', [
                'decision' => 'approve',
            ])
            ->assertUnprocessable();
    }
}

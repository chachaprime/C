<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\PaymentLedgerJournal;
use App\Models\Role;
use App\Models\SellerPayoutRequest;
use App\Models\SellerWalletAccount;
use App\Models\SellerWalletEntry;
use App\Models\User;
use App\Services\Payments\SellerPayoutAdministrationService;
use App\Services\Payments\SellerPayoutRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPayoutReconciliationApiTest extends TestCase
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

    private function payout(): SellerPayoutRequest
    {
        $business = Business::query()->create([
            'name' => 'Reconciliation Seller',
            'slug' => 'reconciliation-seller',
            'business_type' => 'seller',
            'status' => 'active',
        ]);
        $wallet = SellerWalletAccount::query()->create([
            'business_id' => $business->id, 'currency_code' => 'PKR', 'status' => 'active',
        ]);
        SellerWalletEntry::query()->create([
            'wallet_account_id' => $wallet->id, 'business_id' => $business->id,
            'entry_type' => 'sale_proceeds', 'direction' => 'credit', 'amount_minor' => 10000,
            'currency_code' => 'PKR', 'source_type' => 'test_funding', 'source_id' => $wallet->id,
            'description' => 'Funding', 'posted_at' => now(),
        ]);

        return app(SellerPayoutRequestService::class)->request(
            $wallet->id, 5000, 'reconcile-'.uniqid(), null, 'bank_transfer', 'vault-token'
        );
    }

    public function test_paid_payout_is_matched_only_when_ledger_journal_is_balanced(): void
    {
        $admin = $this->admin();
        $payout = $this->payout();
        $service = app(SellerPayoutAdministrationService::class);
        $service->review($payout->id, $admin->id, 'approve');
        $service->markProcessing($payout->id, $admin->id);
        $service->recordVerifiedOutcome($payout->id, true, 'provider-'.uniqid(), null, ['verified' => true]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/payout-reconciliation');

        $response->assertOk()
            ->assertJsonPath('data.0.status', 'paid')
            ->assertJsonPath('data.0.ledger_balanced', true)
            ->assertJsonPath('data.0.reconciliation_status', 'matched')
            ->assertJsonPath('summary.review_required', 0);

        $this->assertDatabaseCount('payment_ledger_journals', 1);
    }

    public function test_paid_payout_without_ledger_is_flagged_without_mutating_financial_records(): void
    {
        $admin = $this->admin();
        $payout = $this->payout();
        $payout->forceFill(['status' => 'paid'])->save();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/payout-reconciliation')
            ->assertOk()
            ->assertJsonPath('data.0.reconciliation_status', 'review_required')
            ->assertJsonPath('data.0.issues.0', 'paid_without_ledger_journal');

        $this->assertDatabaseCount('payment_ledger_journals', 0);
        $this->assertSame('paid', $payout->fresh()->status);
    }

    public function test_non_admin_cannot_access_reconciliation(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/payout-reconciliation')
            ->assertForbidden();
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\CommissionRule;
use App\Models\CommissionRuleEvent;
use App\Models\Role;
use App\Models\SellerAdjustmentProposal;
use App\Models\SellerAdjustmentProposalEvent;
use App\Models\SellerPayoutRequestEvent;
use App\Models\SellerWalletAccount;
use App\Models\SellerWalletEntry;
use App\Services\Payments\SellerPayoutRequestService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminFinanceAuditApiTest extends TestCase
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

    private function seller(): Business
    {
        return Business::query()->create([
            'name' => 'Audit Seller', 'slug' => 'audit-seller',
            'business_type' => 'seller', 'status' => 'active',
        ]);
    }

    public function test_finance_audit_feed_combines_adjustment_and_commission_events(): void
    {
        $admin = $this->admin();
        $seller = $this->seller();

        $rule = CommissionRule::query()->create([
            'business_id' => $seller->id, 'commission_rate' => 12.5,
            'effective_from' => '2026-12-01', 'is_active' => true, 'created_by' => $admin->id,
        ]);
        CommissionRuleEvent::query()->create([
            'commission_rule_id' => $rule->id, 'event_type' => 'created',
            'new_rate' => 12.5, 'new_active' => true,
            'note' => 'Commission rule created.', 'actor_id' => $admin->id,
        ]);

        $proposal = SellerAdjustmentProposal::query()->create([
            'business_id' => $seller->id, 'adjustment_type' => 'fee',
            'direction' => 'debit', 'amount' => 50, 'currency_code' => 'PKR',
            'reason' => 'Audit feed test proposal.', 'status' => 'pending_review',
            'created_by' => $admin->id,
        ]);
        SellerAdjustmentProposalEvent::query()->create([
            'proposal_id' => $proposal->id, 'event_type' => 'submitted',
            'from_status' => null, 'to_status' => 'pending_review',
            'note' => 'Audit feed test proposal.', 'actor_id' => $admin->id,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/finance-audit?business_id='.$seller->id);

        $response->assertOk()
            ->assertJsonPath('events.total', 2)
            ->assertJsonFragment(['source_type' => 'commission_rule', 'event_type' => 'created'])
            ->assertJsonFragment(['source_type' => 'adjustment', 'event_type' => 'submitted'])
            ->assertJsonFragment(['business_name' => 'Audit Seller']);
    }


    public function test_finance_audit_feed_includes_seller_payout_workflow_events(): void
    {
        $admin = $this->admin();
        $seller = $this->seller();
        $wallet = SellerWalletAccount::query()->create([
            'business_id' => $seller->id,
            'currency_code' => 'PKR',
            'status' => 'active',
        ]);
        SellerWalletEntry::query()->create([
            'wallet_account_id' => $wallet->id,
            'business_id' => $seller->id,
            'entry_type' => 'sale_proceeds',
            'direction' => 'credit',
            'amount_minor' => 5000,
            'currency_code' => 'PKR',
            'source_type' => 'audit_test_credit',
            'source_id' => $wallet->id,
            'description' => 'Audit feed funding',
            'posted_at' => now(),
        ]);
        $payout = app(SellerPayoutRequestService::class)->request(
            $wallet->id, 2000, 'audit-payout-001', $admin->id, 'bank_transfer', 'vault-token-audit'
        );
        SellerPayoutRequestEvent::query()->create([
            'payout_request_id' => $payout->id,
            'actor_id' => $admin->id,
            'event_type' => 'reviewed',
            'from_status' => 'requested',
            'to_status' => 'approved',
            'note' => 'Approved for processing',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/finance-audit?business_id='.$seller->id);

        $response->assertOk()
            ->assertJsonPath('events.total', 1)
            ->assertJsonFragment(['source_type' => 'seller_payout', 'event_type' => 'reviewed'])
            ->assertJsonFragment(['business_name' => 'Audit Seller']);
    }

    public function test_creating_a_commission_rule_writes_an_audit_event(): void
    {
        $admin = $this->admin();
        $seller = $this->seller();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/commission-rules', [
                'business_id' => $seller->id,
                'commission_rate' => 8.5,
                'effective_from' => '2026-12-01',
                'is_active' => true,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('commission_rule_events', [
            'event_type' => 'created',
            'new_active' => 1,
            'actor_id' => $admin->id,
        ]);
    }

    public function test_finance_audit_feed_is_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/finance-audit')
            ->assertForbidden();
    }
}

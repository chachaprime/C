<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Role;
use App\Models\SellerAdjustmentProposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminSellerAdjustmentApiTest extends TestCase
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

    private function business(): Business
    {
        return Business::query()->create([
            'name' => 'Adjustment Seller',
            'slug' => 'adjustment-seller',
            'business_type' => 'seller',
            'status' => 'active',
        ]);
    }

    public function test_super_admin_can_create_pending_adjustment_proposal_without_applying_it(): void
    {
        $admin = $this->superAdmin();
        $business = $this->business();

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/seller-adjustments', [
            'business_id' => $business->id,
            'adjustment_type' => 'refund',
            'direction' => 'debit',
            'amount' => 125.50,
            'currency_code' => 'pkr',
            'reference' => 'ORDER-1001',
            'reason' => 'Customer refund proposal for returned item.',
        ]);

        $response->assertCreated()
            ->assertJsonPath('proposal.status', 'pending_review')
            ->assertJsonPath('proposal.currency_code', 'PKR')
            ->assertJsonPath('proposal.reference', 'ORDER-1001');

        $this->assertDatabaseHas('seller_adjustment_proposals', [
            'business_id' => $business->id,
            'status' => 'pending_review',
            'amount' => '125.50',
            'currency_code' => 'PKR',
        ]);
        $this->assertSame(1, SellerAdjustmentProposal::query()->count());
    }

    public function test_non_admin_cannot_create_adjustment_proposal(): void
    {
        $user = User::factory()->create();
        $business = $this->business();

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/access/seller-adjustments', [
            'business_id' => $business->id,
            'adjustment_type' => 'fee',
            'direction' => 'debit',
            'amount' => 10,
            'currency_code' => 'CNY',
            'reason' => 'Test fee proposal.',
        ])->assertForbidden();
    }

    public function test_super_admin_can_list_adjustment_proposals_with_seller_and_type_filters(): void
    {
        $admin = $this->superAdmin();
        $business = $this->business();
        SellerAdjustmentProposal::query()->create([
            'business_id' => $business->id,
            'adjustment_type' => 'refund',
            'direction' => 'debit',
            'amount' => 40,
            'currency_code' => 'PKR',
            'reason' => 'Returned item refund review.',
            'status' => 'pending_review',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/seller-adjustments?business_id='.$business->id.'&adjustment_type=refund')
            ->assertOk()
            ->assertJsonPath('proposals.total', 1)
            ->assertJsonPath('proposals.data.0.status', 'pending_review')
            ->assertJsonPath('proposals.data.0.business.name', 'Adjustment Seller');
    }

    public function test_different_super_admin_can_approve_proposal_and_audit_event_is_recorded(): void
    {
        $creator = $this->superAdmin();
        $reviewer = $this->superAdmin();
        $business = $this->business();
        $proposal = SellerAdjustmentProposal::query()->create([
            'business_id' => $business->id, 'adjustment_type' => 'refund',
            'direction' => 'debit', 'amount' => 75, 'currency_code' => 'PKR',
            'reason' => 'Refund request for returned goods.', 'status' => 'pending_review',
            'created_by' => $creator->id,
        ]);

        $this->actingAs($reviewer, 'sanctum')
            ->postJson('/api/v1/admin/access/seller-adjustments/'.$proposal->id.'/review', [
                'decision' => 'approved', 'review_note' => 'Documents checked and approved.',
            ])
            ->assertOk()
            ->assertJsonPath('proposal.status', 'approved')
            ->assertJsonPath('proposal.reviewer.id', $reviewer->id);

        $this->assertDatabaseHas('seller_adjustment_proposal_events', [
            'proposal_id' => $proposal->id, 'event_type' => 'reviewed',
            'from_status' => 'pending_review', 'to_status' => 'approved',
            'actor_id' => $reviewer->id,
        ]);
        $this->assertDatabaseHas('seller_adjustment_proposals', [
            'id' => $proposal->id, 'status' => 'approved', 'reviewed_by' => $reviewer->id,
        ]);
    }

    public function test_proposal_creator_cannot_review_own_proposal_and_final_decision_cannot_be_changed(): void
    {
        $creator = $this->superAdmin();
        $business = $this->business();
        $proposal = SellerAdjustmentProposal::query()->create([
            'business_id' => $business->id, 'adjustment_type' => 'fee',
            'direction' => 'debit', 'amount' => 20, 'currency_code' => 'CNY',
            'reason' => 'Proposed service fee adjustment.', 'status' => 'pending_review',
            'created_by' => $creator->id,
        ]);

        $this->actingAs($creator, 'sanctum')
            ->postJson('/api/v1/admin/access/seller-adjustments/'.$proposal->id.'/review', [
                'decision' => 'approved', 'review_note' => 'Reviewed by creator.',
            ])->assertForbidden();

        $reviewer = $this->superAdmin();
        $this->actingAs($reviewer, 'sanctum')
            ->postJson('/api/v1/admin/access/seller-adjustments/'.$proposal->id.'/review', [
                'decision' => 'rejected', 'review_note' => 'Supporting evidence was insufficient.',
            ])->assertOk();

        $this->actingAs($creator, 'sanctum')
            ->postJson('/api/v1/admin/access/seller-adjustments/'.$proposal->id.'/review', [
                'decision' => 'approved', 'review_note' => 'Trying to change final decision.',
            ])->assertConflict();
    }

    public function test_adjustment_proposal_requires_positive_amount_and_reason(): void
    {
        $admin = $this->superAdmin();
        $business = $this->business();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/seller-adjustments', [
            'business_id' => $business->id,
            'adjustment_type' => 'refund',
            'direction' => 'debit',
            'amount' => 0,
            'currency_code' => 'AED',
            'reason' => 'No.',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['amount', 'reason']);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AffiliateLinkApiTest extends TestCase
{
    use RefreshDatabase;

    private function affiliate(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'affiliate'], ['name' => 'Affiliate Partner', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        return $user;
    }

    public function test_affiliate_can_pause_and_reactivate_own_referral_link(): void
    {
        $user = $this->affiliate();
        $created = $this->actingAs($user, 'sanctum')->postJson('/api/v1/affiliate/links', [
            'label' => 'Summer campaign',
            'destination_path' => '/products/summer',
        ])->assertCreated()->assertJsonPath('link.is_active', 1);

        $linkId = $created->json('link.id');
        $this->patchJson('/api/v1/affiliate/links/'.$linkId, ['is_active' => false])
            ->assertOk()->assertJsonPath('link.is_active', 0);
        $this->patchJson('/api/v1/affiliate/links/'.$linkId, ['is_active' => true])
            ->assertOk()->assertJsonPath('link.is_active', 1);

        $this->assertDatabaseHas('affiliate_links', ['id' => $linkId, 'user_id' => $user->id, 'is_active' => true]);
    }

    public function test_affiliate_cannot_edit_another_users_referral_link(): void
    {
        $owner = $this->affiliate();
        $other = $this->affiliate();
        $created = $this->actingAs($owner, 'sanctum')->postJson('/api/v1/affiliate/links', [
            'label' => 'Owner link',
            'destination_path' => '/products/owner',
        ])->assertCreated();

        $linkId = $created->json('link.id');
        $this->actingAs($other, 'sanctum')
            ->patchJson('/api/v1/affiliate/links/'.$linkId, ['is_active' => false])
            ->assertNotFound();

        $this->assertDatabaseHas('affiliate_links', ['id' => $linkId, 'user_id' => $owner->id, 'is_active' => true]);
    }

    public function test_affiliate_can_create_and_pause_owned_marketing_campaign(): void
    {
        $user = $this->affiliate();
        $created = $this->actingAs($user, 'sanctum')->postJson('/api/v1/affiliate/campaigns', [
            'campaign_name' => 'Winter promotion',
            'channel_code' => 'instagram',
            'budget_minor' => 25000,
            'currency_code' => 'usd',
            'target_audience' => 'Home and lifestyle shoppers',
        ])->assertCreated()
            ->assertJsonPath('campaign.status', 'draft')
            ->assertJsonPath('campaign.currency_code', 'USD');

        $campaignId = $created->json('campaign.id');
        $this->patchJson('/api/v1/affiliate/campaigns/'.$campaignId, ['status' => 'active'])
            ->assertOk()->assertJsonPath('campaign.status', 'active');
        $this->patchJson('/api/v1/affiliate/campaigns/'.$campaignId, ['status' => 'paused'])
            ->assertOk()->assertJsonPath('campaign.status', 'paused');

        $this->getJson('/api/v1/affiliate/campaigns')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $campaignId);
        $this->assertDatabaseHas('affiliate_campaigns', [
            'id' => $campaignId, 'affiliate_user_id' => $user->id, 'status' => 'paused',
        ]);
    }

    public function test_affiliate_cannot_attach_another_users_tracking_link_to_campaign(): void
    {
        $owner = $this->affiliate();
        $other = $this->affiliate();
        $link = $this->actingAs($owner, 'sanctum')->postJson('/api/v1/affiliate/links', [
            'label' => 'Private link',
            'destination_path' => '/products/private',
        ])->assertCreated();
        $linkId = $link->json('link.id');

        $this->actingAs($other, 'sanctum')->postJson('/api/v1/affiliate/campaigns', [
            'campaign_name' => 'Unauthorized attachment',
            'channel_code' => 'social',
            'currency_code' => 'USD',
            'tracking_link_id' => $linkId,
        ])->assertNotFound();

        $this->assertDatabaseCount('affiliate_campaigns', 0);
    }
    public function test_influencer_can_use_creator_campaign_and_tracking_tools(): void
    {
        $role = Role::query()->firstOrCreate(['code' => 'influencer'], ['name' => 'Influencer', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);

        $created = $this->actingAs($user, 'sanctum')->postJson('/api/v1/affiliate/links', [
            'label' => 'Creator product recommendation',
            'destination_path' => '/products/creator-pick',
        ])->assertCreated();
        $linkId = $created->json('link.id');

        $this->postJson('/api/v1/affiliate/campaigns', [
            'campaign_name' => 'Creator launch',
            'channel_code' => 'instagram',
            'currency_code' => 'USD',
            'tracking_link_id' => $linkId,
        ])->assertCreated()->assertJsonPath('campaign.status', 'draft');

        $this->getJson('/api/v1/affiliate/dashboard')
            ->assertOk()
            ->assertJsonPath('summary.links', 1)
            ->assertJsonCount(1, 'campaigns');
    }

}

<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InfluencerWorkspaceApiTest extends TestCase
{
    use RefreshDatabase;

    private function influencer(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'influencer'], ['name' => 'Influencer', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        return $user;
    }

    public function test_influencer_can_save_profile_and_manage_own_social_channels(): void
    {
        $user = $this->influencer();

        $this->actingAs($user, 'sanctum')->putJson('/api/v1/influencer/profile', [
            'display_name' => 'Creator Studio',
            'bio' => 'Product reviews and lifestyle content.',
            'content_niche' => 'Lifestyle',
            'primary_language' => 'English',
            'website_url' => 'https://creator.example',
        ])->assertOk()
            ->assertJsonPath('profile.display_name', 'Creator Studio')
            ->assertJsonPath('profile.status', 'draft');

        $created = $this->postJson('/api/v1/influencer/channels', [
            'platform_code' => 'instagram',
            'handle' => '@creator',
            'profile_url' => 'https://instagram.com/creator',
            'follower_count' => 12000,
            'engagement_rate' => 4.5,
        ])->assertCreated()
            ->assertJsonPath('social_account.verification_status', 'unverified')
            ->assertJsonPath('social_account.follower_count', 12000);

        $id = $created->json('social_account.id');
        $this->patchJson('/api/v1/influencer/channels/'.$id, [
            'follower_count' => 13000,
        ])->assertOk()->assertJsonPath('social_account.follower_count', 13000);

        $this->getJson('/api/v1/influencer/profile')
            ->assertOk()
            ->assertJsonPath('profile.display_name', 'Creator Studio')
            ->assertJsonCount(1, 'social_accounts');

        $this->deleteJson('/api/v1/influencer/channels/'.$id)
            ->assertOk();
        $this->assertDatabaseMissing('influencer_social_accounts', ['id' => $id]);
    }

    public function test_influencer_cannot_modify_another_creators_social_channel(): void
    {
        $owner = $this->influencer();
        $other = $this->influencer();
        $channelId = \Illuminate\Support\Facades\DB::table('influencer_social_accounts')->insertGetId([
            'user_id' => $owner->id,
            'platform_code' => 'youtube',
            'handle' => 'owner-channel',
            'profile_url' => 'https://youtube.com/@owner-channel',
            'follower_count' => 500,
            'verification_status' => 'unverified',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($other, 'sanctum')
            ->patchJson('/api/v1/influencer/channels/'.$channelId, ['follower_count' => 999])
            ->assertNotFound();

        $this->assertDatabaseHas('influencer_social_accounts', [
            'id' => $channelId,
            'user_id' => $owner->id,
            'follower_count' => 500,
        ]);
    }
}

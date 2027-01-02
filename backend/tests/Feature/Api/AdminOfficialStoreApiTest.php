<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\ChachaIdentitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminOfficialStoreApiTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function super_admin_can_create_the_chacha_official_store_once(): void
    {
        $this->seed(ChachaIdentitySeeder::class);
        $user = User::factory()->create();
        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);

        $first = $this->actingAs($user)->postJson('/api/v1/admin/access/businesses/official-store');
        $first->assertCreated()
            ->assertJsonPath('data.name', 'CHACHA Official Store')
            ->assertJsonPath('data.is_official', true);

        $second = $this->actingAs($user)->postJson('/api/v1/admin/access/businesses/official-store');
        $second->assertOk()
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('businesses', 1);
        $this->assertDatabaseHas('businesses', [
            'official_store_code' => 'chacha',
            'business_type' => 'official_store',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('business_members', [
            'business_id' => $first->json('data.id'),
            'user_id' => $user->id,
            'role_id' => Role::query()->where('code', 'seller')->value('id'),
            'status' => 'active',
        ]);
    }

    #[Test]
    public function seller_business_list_identifies_the_chacha_official_store(): void
    {
        $this->seed(ChachaIdentitySeeder::class);
        $user = User::factory()->create();
        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);

        $this->actingAs($user)
            ->postJson('/api/v1/admin/access/businesses/official-store')
            ->assertCreated();

        $this->actingAs($user)
            ->getJson('/api/v1/seller/businesses')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'CHACHA Official Store')
            ->assertJsonPath('data.0.official_store_code', 'chacha')
            ->assertJsonPath('data.0.is_official', true);
    }

    #[Test]
    public function non_admin_cannot_create_the_chacha_official_store(): void
    {
        $this->seed(ChachaIdentitySeeder::class);
        $user = User::factory()->create();
        $role = Role::query()->where('code', 'customer')->firstOrFail();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);

        $this->actingAs($user)
            ->postJson('/api/v1/admin/access/businesses/official-store')
            ->assertForbidden();

        $this->assertDatabaseCount('businesses', 0);
    }
}

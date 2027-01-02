<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RiderLiveLocationApiTest extends TestCase
{
    use RefreshDatabase;

    private function approvedRider(): User
    {
        $rider = User::factory()->create();
        $role = Role::query()->create([
            'name' => 'Rider',
            'code' => 'rider',
            'guard_name' => 'web',
            'is_system' => true,
        ]);
        $rider->roles()->attach($role->id, ['assigned_at' => now()]);
        $rider->riderProfile()->create([
            'approval_status' => 'approved',
            'availability_status' => 'available',
            'approved_at' => now(),
        ]);

        return $rider;
    }

    public function test_approved_rider_can_share_and_stop_live_location(): void
    {
        $rider = $this->approvedRider();

        $this->actingAs($rider, 'sanctum')
            ->postJson('/api/v1/rider/location', [
                'latitude' => 31.5204,
                'longitude' => 74.3587,
            ])
            ->assertOk()
            ->assertJsonPath('rider_profile.location_sharing_enabled', true)
            ->assertJsonPath('rider_profile.latitude', 31.5204)
            ->assertJsonPath('rider_profile.longitude', 74.3587);

        $this->actingAs($rider, 'sanctum')
            ->deleteJson('/api/v1/rider/location')
            ->assertOk();

        $this->assertFalse($rider->riderProfile()->firstOrFail()->location_sharing_enabled);
        $this->assertNull($rider->riderProfile()->firstOrFail()->latitude);
    }

    public function test_unapproved_rider_cannot_share_live_location(): void
    {
        $rider = User::factory()->create();
        $role = Role::query()->create([
            'name' => 'Rider',
            'code' => 'rider',
            'guard_name' => 'web',
            'is_system' => true,
        ]);
        $rider->roles()->attach($role->id, ['assigned_at' => now()]);
        $rider->riderProfile()->create([
            'approval_status' => 'pending',
            'availability_status' => 'offline',
        ]);

        $this->actingAs($rider, 'sanctum')
            ->postJson('/api/v1/rider/location', [
                'latitude' => 31.5204,
                'longitude' => 74.3587,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');
    }

    public function test_location_coordinates_are_validated(): void
    {
        $rider = $this->approvedRider();

        $this->actingAs($rider, 'sanctum')
            ->postJson('/api/v1/rider/location', [
                'latitude' => 120,
                'longitude' => 200,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['latitude', 'longitude']);
    }
}

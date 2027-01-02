<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RiderSafetyApiTest extends TestCase
{
    use RefreshDatabase;

    private function rider(string $approval = 'approved'): User
    {
        $rider = User::factory()->create();
        $role = Role::query()->firstOrCreate(['code' => 'rider'], ['name' => 'Rider', 'guard_name' => 'web', 'is_system' => true]);
        $rider->roles()->attach($role->id, ['assigned_at' => now()]);
        $rider->riderProfile()->create(['approval_status' => $approval, 'availability_status' => 'available']);
        return $rider;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $role = Role::query()->create(['name' => 'Super Admin', 'code' => 'super_admin', 'guard_name' => 'web', 'is_system' => true]);
        $admin->roles()->attach($role->id, ['assigned_at' => now()]);
        return $admin;
    }

    public function test_approved_rider_can_raise_sos_and_admin_can_acknowledge_and_resolve(): void
    {
        $rider = $this->rider();
        $admin = $this->admin();

        $response = $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/safety/incidents', [
            'incident_type' => 'emergency_sos',
            'description' => 'Need urgent assistance',
            'latitude' => 31.5204,
            'longitude' => 74.3587,
        ])->assertCreated()->assertJsonPath('incident.status', 'open')
            ->assertJsonPath('incident.severity', 'critical');

        $id = $response->json('incident.id');
        $this->assertSame('busy', $rider->riderProfile()->firstOrFail()->availability_status);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/rider-safety')
            ->assertOk()->assertJsonPath('live_duty.open_incidents', 1);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/rider-safety/incidents/'.$id.'/acknowledge')
            ->assertOk()->assertJsonPath('incident.status', 'acknowledged');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/rider-safety/incidents/'.$id.'/resolve', ['resolution_note' => 'Rider contacted and safe'])
            ->assertOk()->assertJsonPath('incident.status', 'resolved');
    }

    public function test_unapproved_rider_cannot_submit_safety_incident(): void
    {
        $rider = $this->rider('pending');
        $this->actingAs($rider, 'sanctum')
            ->postJson('/api/v1/rider/safety/incidents', ['incident_type' => 'accident'])
            ->assertUnprocessable()->assertJsonValidationErrors('rider');
    }

    public function test_rider_incidents_are_private_to_the_authenticated_rider(): void
    {
        $rider = $this->rider();
        $other = $this->rider();
        $this->actingAs($rider, 'sanctum')
            ->postJson('/api/v1/rider/safety/incidents', ['incident_type' => 'vehicle_breakdown'])
            ->assertCreated();

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/v1/rider/safety')
            ->assertOk()->assertJsonCount(0, 'history');
    }
}

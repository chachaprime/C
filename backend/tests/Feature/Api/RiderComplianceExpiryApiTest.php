<?php

namespace Tests\Feature\Api;

use App\Models\RiderInsurancePolicy;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RiderComplianceExpiryApiTest extends TestCase
{
    use RefreshDatabase;

    private function rider(): User
    {
        $rider = User::factory()->create();
        $role = Role::query()->firstOrCreate(['code'=>'rider'], ['name'=>'Rider','guard_name'=>'web','is_system'=>true]);
        $rider->roles()->attach($role->id, ['assigned_at'=>now()]);
        $rider->riderProfile()->create(['approval_status'=>'approved','availability_status'=>'available']);
        return $rider;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $role = Role::query()->firstOrCreate(['code'=>'super_admin'], ['name'=>'Super Admin','guard_name'=>'web','is_system'=>true]);
        $admin->roles()->attach($role->id, ['assigned_at'=>now()]);
        return $admin;
    }

    public function test_expiry_command_marks_only_verified_policies_that_have_expired(): void
    {
        $rider = $this->rider();
        $expired = RiderInsurancePolicy::query()->create([
            'rider_id'=>$rider->id,'insurer'=>'Insurer A','policy_number'=>'EXPIRED-1',
            'starts_on'=>today()->subYear(),'expires_on'=>today()->subDay(),'status'=>'verified',
        ]);
        $active = RiderInsurancePolicy::query()->create([
            'rider_id'=>$rider->id,'insurer'=>'Insurer A','policy_number'=>'ACTIVE-1',
            'starts_on'=>today()->subDay(),'expires_on'=>today()->addMonth(),'status'=>'verified',
        ]);
        $pending = RiderInsurancePolicy::query()->create([
            'rider_id'=>$rider->id,'insurer'=>'Insurer A','policy_number'=>'PENDING-1',
            'starts_on'=>today()->subYear(),'expires_on'=>today()->subDay(),'status'=>'pending',
        ]);

        $this->artisan('chacha:rider-insurance:expire')->assertSuccessful();

        $this->assertDatabaseHas('rider_insurance_policies', ['id'=>$expired->id,'status'=>'expired']);
        $this->assertDatabaseHas('rider_insurance_policies', ['id'=>$active->id,'status'=>'verified']);
        $this->assertDatabaseHas('rider_insurance_policies', ['id'=>$pending->id,'status'=>'pending']);
    }

    public function test_admin_and_rider_compliance_summaries_expose_expiry_and_action_counts(): void
    {
        $rider = $this->rider();
        RiderInsurancePolicy::query()->create([
            'rider_id'=>$rider->id,'insurer'=>'Insurer B','policy_number'=>'DUE-30',
            'starts_on'=>today()->subMonth(),'expires_on'=>today()->addDays(10),'status'=>'verified',
        ]);
        $this->actingAs($rider,'sanctum')->getJson('/api/v1/rider/compliance')->assertOk()
            ->assertJsonPath('compliance_alerts.insurance_expiring_30_days',1);
        $this->actingAs($this->admin(),'sanctum')->getJson('/api/v1/admin/access/rider-compliance')->assertOk()
            ->assertJsonPath('compliance_summary.insurance_expiring_30_days',1)
            ->assertJsonPath('compliance_summary.pending_insurance',0);
    }
}

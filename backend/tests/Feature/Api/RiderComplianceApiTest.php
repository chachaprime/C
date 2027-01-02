<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RiderComplianceApiTest extends TestCase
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

    public function test_rider_can_submit_insurance_claim_training_and_vehicle_inspection_for_review(): void
    {
        $rider=$this->rider();$admin=$this->admin();
        $this->actingAs($admin,'sanctum')->postJson('/api/v1/admin/access/rider-compliance/courses',['title'=>'Defensive Riding'])->assertCreated();
        $courseId=\App\Models\RiderSafetyCourse::query()->firstOrFail()->id;
        $this->actingAs($rider,'sanctum')->postJson('/api/v1/rider/compliance/insurance',[
            'insurer'=>'CHACHA partner insurer','policy_number'=>'POL-001','starts_on'=>now()->toDateString(),'expires_on'=>now()->addYear()->toDateString(),
        ])->assertCreated()->assertJsonPath('policy.status','pending');
        $this->actingAs($rider,'sanctum')->postJson('/api/v1/rider/compliance/claims',[
            'claim_type'=>'vehicle_damage','incident_date'=>now()->toDateString(),'description'=>'Vehicle damaged during delivery.',
            'claimed_amount_minor'=>250000,'currency'=>'PKR',
        ])->assertCreated()->assertJsonPath('claim.status','submitted');
        $this->actingAs($rider,'sanctum')->postJson('/api/v1/rider/compliance/training',[
            'course_id'=>$courseId,'completed_on'=>now()->toDateString(),
        ])->assertCreated()->assertJsonPath('training_record.status','pending');
        $this->actingAs($rider,'sanctum')->postJson('/api/v1/rider/compliance/inspections',[
            'inspected_on'=>now()->toDateString(),'checklist'=>['brakes'=>true,'tyres'=>true,'lights'=>true],
        ])->assertCreated()->assertJsonPath('inspection.status','pending');
        $this->actingAs($admin,'sanctum')->getJson('/api/v1/admin/access/rider-compliance')->assertOk()
            ->assertJsonPath('insurance_policies.total',1)->assertJsonPath('accident_claims.total',1)
            ->assertJsonPath('training_records.total',1)->assertJsonPath('vehicle_inspections.total',1);
    }

    public function test_rider_cannot_claim_against_another_riders_incident(): void
    {
        $rider=$this->rider();$other=$this->rider();
        $incident=\App\Models\RiderSafetyIncident::query()->create([
            'rider_id'=>$other->id,'incident_type'=>'accident','severity'=>'urgent','status'=>'open','reported_at'=>now(),
        ]);
        $this->actingAs($rider,'sanctum')->postJson('/api/v1/rider/compliance/claims',[
            'incident_id'=>$incident->id,'claim_type'=>'injury','incident_date'=>now()->toDateString(),'description'=>'Claim details',
        ])->assertUnprocessable()->assertJsonValidationErrors('incident_id');
    }

    public function test_only_admin_can_verify_submitted_compliance_records(): void
    {
        $rider=$this->rider();
        $this->actingAs($rider,'sanctum')->postJson('/api/v1/admin/access/rider-compliance/courses',['title'=>'Not allowed'])->assertForbidden();
    }
}

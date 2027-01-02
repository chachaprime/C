<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\RiderVehicle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RiderFleetApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $code): User
    {
        $user = User::factory()->create();
        $role = Role::query()->firstOrCreate(['code'=>$code], ['name'=>ucwords(str_replace('_',' ',$code)),'guard_name'=>'web','is_system'=>true]);
        $user->roles()->attach($role->id, ['assigned_at'=>now()]);
        if ($code === 'rider') $user->riderProfile()->create(['approval_status'=>'approved','availability_status'=>'available']);
        return $user;
    }

    public function test_admin_can_register_and_assign_vehicle_to_approved_rider(): void
    {
        $admin = $this->userWithRole('super_admin');
        $rider = $this->userWithRole('rider');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/rider-fleet/vehicles', [
            'rider_id'=>$rider->id,'vehicle_type'=>'motorcycle','registration_number'=>'FLEET-100',
            'ownership_type'=>'chacha_owned','status'=>'available','odometer_km'=>1200,
        ])->assertCreated()->assertJsonPath('vehicle.status','assigned')->assertJsonPath('vehicle.rider_id',$rider->id);
    }

    public function test_rider_can_submit_maintenance_and_fuel_logs_only_for_assigned_vehicle(): void
    {
        $rider = $this->userWithRole('rider');
        $other = $this->userWithRole('rider');
        $vehicle = RiderVehicle::query()->create([
            'rider_id'=>$rider->id,'vehicle_type'=>'motorcycle','registration_number'=>'FLEET-101',
            'ownership_type'=>'rider_owned','status'=>'assigned','odometer_km'=>1000,
        ]);
        $otherVehicle = RiderVehicle::query()->create([
            'rider_id'=>$other->id,'vehicle_type'=>'motorcycle','registration_number'=>'FLEET-102',
            'ownership_type'=>'rider_owned','status'=>'assigned','odometer_km'=>500,
        ]);

        $this->actingAs($rider, 'sanctum')->postJson("/api/v1/rider/fleet/vehicles/{$vehicle->id}/maintenance", [
            'maintenance_type'=>'routine_service','description'=>'Oil and filter change','odometer_km'=>1100,
        ])->assertCreated();

        $this->actingAs($rider, 'sanctum')->postJson("/api/v1/rider/fleet/vehicles/{$vehicle->id}/fuel-logs", [
            'filled_on'=>today()->toDateString(),'odometer_km'=>1150,'quantity_litres'=>4.25,
            'amount_minor'=>85000,'currency'=>'PKR','station'=>'Test station',
        ])->assertCreated();

        $this->actingAs($rider, 'sanctum')->postJson("/api/v1/rider/fleet/vehicles/{$otherVehicle->id}/maintenance", [
            'maintenance_type'=>'repair','description'=>'Not my vehicle',
        ])->assertNotFound();

        $this->assertDatabaseHas('rider_vehicles',['id'=>$vehicle->id,'odometer_km'=>1150]);
        $this->assertDatabaseHas('rider_vehicle_maintenance',['vehicle_id'=>$vehicle->id,'status'=>'submitted']);
        $this->assertDatabaseHas('rider_vehicle_fuel_logs',['vehicle_id'=>$vehicle->id,'status'=>'submitted']);
    }

    public function test_admin_can_review_maintenance_and_fuel_records(): void
    {
        $admin = $this->userWithRole('super_admin');
        $rider = $this->userWithRole('rider');
        $vehicle = RiderVehicle::query()->create([
            'rider_id'=>$rider->id,'vehicle_type'=>'motorcycle','registration_number'=>'FLEET-103',
            'ownership_type'=>'rider_owned','status'=>'assigned','odometer_km'=>1000,
        ]);
        $this->actingAs($rider, 'sanctum')->postJson("/api/v1/rider/fleet/vehicles/{$vehicle->id}/maintenance", [
            'maintenance_type'=>'brakes','description'=>'Brake pad replacement',
        ])->assertCreated();
        $this->actingAs($rider, 'sanctum')->postJson("/api/v1/rider/fleet/vehicles/{$vehicle->id}/fuel-logs", [
            'filled_on'=>today()->toDateString(),'odometer_km'=>1010,'quantity_litres'=>3.5,
            'amount_minor'=>70000,'currency'=>'PKR',
        ])->assertCreated();

        $maintenanceId = \App\Models\RiderVehicleMaintenance::query()->value('id');
        $fuelId = \App\Models\RiderVehicleFuelLog::query()->value('id');
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/access/rider-fleet/maintenance/{$maintenanceId}/review", [
            'status'=>'approved','admin_note'=>'Proceed to service centre.',
        ])->assertOk()->assertJsonPath('maintenance.status','approved');
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/access/rider-fleet/fuel-logs/{$fuelId}/review", [
            'status'=>'approved',
        ])->assertOk()->assertJsonPath('fuel_log.status','approved');
        $this->assertDatabaseHas('rider_vehicles',['id'=>$vehicle->id,'status'=>'maintenance']);
    }

    public function test_approved_rider_fuel_cost_can_be_sent_to_operating_expenses_once(): void
    {
        $admin = $this->userWithRole('super_admin');
        $rider = $this->userWithRole('rider');
        $vehicle = RiderVehicle::query()->create([
            'rider_id'=>$rider->id,'vehicle_type'=>'motorcycle','registration_number'=>'FLEET-104',
            'ownership_type'=>'rider_owned','status'=>'assigned','odometer_km'=>1000,
        ]);
        $this->actingAs($rider, 'sanctum')->postJson("/api/v1/rider/fleet/vehicles/{$vehicle->id}/fuel-logs", [
            'filled_on'=>today()->toDateString(),'odometer_km'=>1010,'quantity_litres'=>3.5,
            'amount_minor'=>70000,'currency'=>'PKR',
        ])->assertCreated();
        $fuelId = \App\Models\RiderVehicleFuelLog::query()->value('id');
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/admin/access/rider-fleet/fuel-logs/{$fuelId}/review", ['status'=>'approved'])->assertOk();
        $this->postJson("/api/v1/admin/access/rider-fleet/fuel-logs/{$fuelId}/create-expense", [])->assertCreated()->assertJsonPath('expense.status','pending_review');
        $this->postJson("/api/v1/admin/access/rider-fleet/fuel-logs/{$fuelId}/create-expense", [])->assertCreated();
        $this->assertDatabaseCount('operating_expenses', 1);
        $this->assertDatabaseHas('operating_expenses', ['source_type'=>'rider_fuel','source_id'=>$fuelId,'amount_minor'=>70000,'status'=>'pending_review']);
        $this->assertDatabaseCount('operating_expense_events', 1);
    }

}

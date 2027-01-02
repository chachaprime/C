<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RiderAttendanceApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $code, string $name): User
    {
        $role = Role::query()->firstOrCreate(['code' => $code], ['name' => $name, 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        return $user;
    }

    private function approvedRider(): User
    {
        $rider = $this->userWithRole('rider', 'Rider');
        $rider->riderProfile()->create(['approval_status' => 'approved', 'availability_status' => 'offline']);
        return $rider;
    }

    public function test_super_admin_can_schedule_shift_and_rider_can_check_in_and_out_once(): void
    {
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $rider = $this->approvedRider();
        $starts = now()->subMinutes(5)->toIso8601String();
        $ends = now()->addHours(3)->toIso8601String();

        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/rider-attendance/shifts', [
            'rider_id' => $rider->id, 'title' => 'Evening delivery duty',
            'starts_at' => $starts, 'ends_at' => $ends, 'timezone' => 'Asia/Karachi',
            'grace_minutes' => 10,
        ])->assertCreated()->assertJsonPath('shift.status', 'scheduled');

        $shiftId = $created->json('shift.id');
        $checkIn = $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/attendance/check-in', [
            'shift_id' => $shiftId,
        ])->assertCreated()->assertJsonPath('attendance.status', 'present');
        $attendanceId = $checkIn->json('attendance.id');

        $this->postJson('/api/v1/rider/attendance/check-in', ['shift_id' => $shiftId])->assertUnprocessable();
        $this->postJson('/api/v1/rider/attendance/'.$attendanceId.'/check-out')
            ->assertOk()->assertJsonPath('attendance.worked_minutes', 0);
        $this->postJson('/api/v1/rider/attendance/'.$attendanceId.'/check-out')->assertUnprocessable();

        $this->assertDatabaseHas('rider_attendances', [
            'id' => $attendanceId, 'rider_id' => $rider->id, 'status' => 'present',
        ]);
    }

    public function test_shift_overlap_is_rejected_and_non_rider_cannot_use_rider_attendance(): void
    {
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $rider = $this->approvedRider();
        $payload = [
            'rider_id' => $rider->id, 'title' => 'Morning duty',
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDay()->addHours(4)->toIso8601String(),
            'timezone' => 'Asia/Tokyo', 'grace_minutes' => 5,
        ];
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/rider-attendance/shifts', $payload)->assertCreated();
        $payload['title'] = 'Overlapping duty';
        $payload['starts_at'] = now()->addDay()->addHour()->toIso8601String();
        $this->postJson('/api/v1/admin/access/rider-attendance/shifts', $payload)->assertUnprocessable();

        $customer = $this->userWithRole('customer', 'Customer');
        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/rider/attendance')->assertForbidden();
    }

    public function test_rider_can_submit_leave_request_and_admin_can_review_it(): void
    {
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $rider = $this->approvedRider();
        $leave = $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/attendance/leave-requests', [
            'starts_on' => now()->addDays(10)->toDateString(),
            'ends_on' => now()->addDays(11)->toDateString(),
            'reason' => 'Personal leave',
        ])->assertCreated()->json('leave_request.id');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/rider-attendance/leave-requests/'.$leave.'/review', [
            'status' => 'approved', 'review_note' => 'Approved by operations.',
        ])->assertOk()->assertJsonPath('leave_request.status', 'approved');

        $this->assertDatabaseHas('rider_leave_requests', ['id' => $leave, 'reviewed_by' => $admin->id, 'status' => 'approved']);
    }
}

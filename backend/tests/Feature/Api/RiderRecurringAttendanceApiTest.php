<?php

namespace Tests\Feature\Api;

use App\Models\RiderAttendance;
use App\Models\RiderShift;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class RiderRecurringAttendanceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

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

    public function test_admin_can_create_recurring_template_and_scheduler_generates_shifts_idempotently(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-30 08:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30 08:00:00', 'UTC'));
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $rider = $this->approvedRider();

        $template = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/rider-attendance/shift-templates', [
            'rider_id' => $rider->id,
            'title' => 'Weekly evening duty',
            'weekday' => CarbonImmutable::today('UTC')->dayOfWeek,
            'starts_at_local' => '18:00',
            'duration_minutes' => 360,
            'timezone' => 'UTC',
            'grace_minutes' => 10,
            'effective_from' => '2026-12-30',
        ])->assertCreated()->assertJsonPath('template.is_active', true);

        $templateId = $template->json('template.id');
        Artisan::call('chacha:rider-shifts:maintain', ['--days' => 14]);
        $this->assertDatabaseHas('rider_shifts', ['template_id' => $templateId, 'rider_id' => $rider->id, 'title' => 'Weekly evening duty']);
        $count = RiderShift::query()->where('template_id', $templateId)->count();

        Artisan::call('chacha:rider-shifts:maintain', ['--days' => 14]);
        $this->assertSame($count, RiderShift::query()->where('template_id', $templateId)->count());

        $this->actingAs($admin, 'sanctum')->patchJson('/api/v1/admin/access/rider-attendance/shift-templates/'.$templateId, [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('template.is_active', false);
    }

    public function test_scheduler_flags_missed_check_in_and_payroll_summary_uses_only_completed_attendance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-30 12:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC'));
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $rider = $this->approvedRider();

        $missed = RiderShift::query()->create([
            'rider_id' => $rider->id, 'title' => 'Missed morning duty',
            'starts_at' => now()->subHours(5), 'ends_at' => now()->subHours(1),
            'timezone' => 'UTC', 'grace_minutes' => 10, 'status' => 'scheduled',
            'created_by' => $admin->id,
        ]);
        $worked = RiderShift::query()->create([
            'rider_id' => $rider->id, 'title' => 'Completed duty',
            'starts_at' => now()->subHours(4), 'ends_at' => now()->addHours(2),
            'timezone' => 'UTC', 'grace_minutes' => 10, 'status' => 'scheduled',
            'created_by' => $admin->id,
        ]);
        $attendance = RiderAttendance::query()->create([
            'rider_id' => $rider->id, 'shift_id' => $worked->id,
            'checked_in_at' => now()->subHours(3), 'status' => 'present',
            'late_minutes' => 0,
        ]);

        Artisan::call('chacha:rider-shifts:maintain', ['--days' => 7]);
        $this->assertDatabaseHas('rider_attendances', [
            'shift_id' => $missed->id, 'status' => 'absent', 'exception_code' => 'missed_check_in',
        ]);

        $this->actingAs($rider, 'sanctum')->postJson('/api/v1/rider/attendance/'.$attendance->id.'/check-out')
            ->assertOk()->assertJsonPath('attendance.exception_code', 'early_check_out');

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/access/rider-attendance/exceptions')
            ->assertOk()->assertJsonCount(2, 'exceptions.data');

        $summary = $this->getJson('/api/v1/admin/access/rider-attendance/payroll-summary?from=2026-12-30&to=2026-12-30')
            ->assertOk()->assertJsonPath('totals.verified_shifts', 1)
            ->assertJsonPath('totals.riders', 1);
        $this->assertSame(180, $summary->json('rows.0.worked_minutes'));
        $this->assertStringContainsString('Amounts are not calculated', $summary->json('basis'));
    }

    public function test_non_admin_cannot_access_recurring_templates_or_payroll_summary(): void
    {
        $rider = $this->approvedRider();
        $this->actingAs($rider, 'sanctum')
            ->getJson('/api/v1/admin/access/rider-attendance/shift-templates')->assertForbidden();
        $this->getJson('/api/v1/admin/access/rider-attendance/payroll-summary?from=2026-12-01&to=2026-12-31')->assertForbidden();
    }
}

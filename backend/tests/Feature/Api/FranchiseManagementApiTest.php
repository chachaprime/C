<?php

namespace Tests\Feature\Api;

use App\Models\Permission;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FranchiseManagementApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $ownerRole = Role::query()->create(['name' => 'Franchise Owner', 'code' => 'franchise']);
        $managerRole = Role::query()->create(['name' => 'Franchise Branch Manager', 'code' => 'franchise_branch_manager']);
        $staffRole = Role::query()->create(['name' => 'Franchise Branch Staff', 'code' => 'franchise_branch_staff']);
        $applicantRole = Role::query()->create(['name' => 'Franchise Applicant', 'code' => 'franchise_applicant']);
        $adminRole = Role::query()->create(['name' => 'Super Admin', 'code' => 'super_admin']);
        $permissions = [
            'franchise.branches.view', 'franchise.branches.manage',
            'franchise.royalties.view', 'franchise.royalties.manage',
            'franchise.royalties.submit', 'franchise.inventory.manage', 'franchise.applications.view',
            'franchise.territories.view', 'franchise.territories.manage',
            'franchise.compliance.view', 'franchise.compliance.manage',
            'franchise.agreements.view', 'franchise.agreements.accept',
        ];
        foreach ($permissions as $code) {
            $permission = Permission::query()->create([
                'name' => ucwords(str_replace('.', ' ', $code)),
                'code' => $code, 'module' => 'franchise',
            ]);
            $ownerRole->permissions()->attach($permission->id);
            if (in_array($code, ['franchise.branches.view', 'franchise.royalties.view', 'franchise.royalties.submit', 'franchise.inventory.manage'], true)) {
                $managerRole->permissions()->attach($permission->id);
            }
            if (in_array($code, ['franchise.branches.view'], true)) {
                $staffRole->permissions()->attach($permission->id);
            }
            if ($code === 'franchise.applications.view') {
                $applicantRole->permissions()->attach($permission->id);
            }
        }

        $country = DB::table('countries')->insertGetId([
            'code' => 'CN', 'name' => 'China', 'currency_code' => 'CNY',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $city = DB::table('cities')->insertGetId([
            'country_id' => $country, 'name' => 'Yiwu', 'slug' => 'yiwu',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $admin = User::factory()->create();
        DB::table('user_roles')->insert([
            'user_id' => $admin->id, 'role_id' => $adminRole->id, 'assigned_at' => now(),
        ]);
        $business = DB::table('businesses')->insertGetId([
            'name' => 'CHACHA Franchise Yiwu', 'slug' => 'chacha-franchise-yiwu',
            'business_type' => 'franchise', 'status' => 'active',
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $business, 'user_id' => $owner->id, 'role_id' => $ownerRole->id,
            'status' => 'active', 'joined_at' => now(),
        ]);

        return compact('owner', 'manager', 'admin', 'business', 'country', 'city', 'ownerRole', 'managerRole', 'staffRole', 'applicantRole');
    }

    public function test_franchise_application_requires_review_and_approval_creates_business_membership(): void
    {
        $f = $this->fixture();
        $payload = [
            'proposed_name' => 'CHACHA Lahore Franchise',
            'legal_name' => 'Lahore Retail Group Ltd',
            'registration_number' => 'REG-7788',
            'country_id' => $f['country'],
            'city_id' => $f['city'],
            'contact_name' => 'Operations Contact',
            'email' => 'franchise@example.test',
            'phone' => '+923001112233',
            'address' => 'Main Market, Lahore',
            'business_plan' => 'Local retail and delivery network plan.',
        ];
        $application = $this->actingAs($f['manager'], 'sanctum')->postJson('/api/v1/franchise-applications', $payload)
            ->assertCreated()->assertJsonPath('application.status', 'pending_review');
        $applicationId = $application->json('application.id');
        $this->assertDatabaseHas('user_roles', ['user_id' => $f['manager']->id, 'role_id' => $f['applicantRole']->id]);

        $this->actingAs($f['admin'], 'sanctum')->postJson('/api/v1/admin/franchise-applications/'.$applicationId.'/review', [
            'decision' => 'approved', 'review_note' => 'Company documents verified and accepted.',
        ])->assertOk()->assertJsonPath('application.status', 'approved');

        $businessId = DB::table('franchise_applications')->where('id', $applicationId)->value('business_id');
        $this->assertDatabaseHas('businesses', ['id' => $businessId, 'business_type' => 'franchise', 'status' => 'active']);
        $this->assertDatabaseHas('business_members', ['business_id' => $businessId, 'user_id' => $f['manager']->id, 'status' => 'active']);
        $this->assertDatabaseHas('user_roles', ['user_id' => $f['manager']->id, 'role_id' => $f['ownerRole']->id]);
        $this->assertDatabaseMissing('user_roles', ['user_id' => $f['manager']->id, 'role_id' => $f['applicantRole']->id]);
    }

    public function test_franchise_owner_creates_branch_and_dedicated_warehouse_then_assigns_manager(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/franchise';
        $created = $this->actingAs($f['owner'], 'sanctum')->postJson($base.'/branches', [
            'branch_name' => 'Yiwu Central Branch', 'branch_code' => 'YIWU-01',
            'city_id' => $f['city'], 'address' => 'No. 88 Market Road',
            'phone' => '+8657988888888', 'opened_on' => now()->toDateString(),
        ])->assertCreated()->assertJsonPath('branch.branch_code', 'YIWU-01');

        $branchId = $created->json('branch.id');
        $warehouseId = $created->json('branch.warehouse_id');
        $this->assertDatabaseHas('warehouses', ['id' => $warehouseId, 'business_id' => $f['business'], 'is_active' => true]);

        $this->actingAs($f['owner'], 'sanctum')->putJson($base.'/branches/'.$branchId.'/manager', [
            'user_id' => $f['manager']->id,
        ])->assertOk()->assertJsonPath('branch.manager.id', $f['manager']->id);
        $this->assertDatabaseHas('franchise_branch_staff', [
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
        ]);

        $this->actingAs($f['manager'], 'sanctum')->getJson($base)
            ->assertOk()->assertJsonCount(1, 'branches')->assertJsonPath('is_owner', false);
    }

    public function test_franchise_owner_assigns_active_business_members_to_branch_staff_roles(): void
    {
        $f = $this->fixture();
        $employee = User::factory()->create();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Staff Assignment Branch', 'branch_code' => 'STAFF-ASSIGN-01',
            'address' => 'Staff Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $employee->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);

        $url = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/staff';
        $this->actingAs($f['owner'], 'sanctum')->postJson($url, [
            'user_id' => $employee->id, 'role_code' => 'inventory_clerk',
        ])->assertCreated()
            ->assertJsonPath('staff.user.id', $employee->id)
            ->assertJsonPath('staff.role_code', 'inventory_clerk')
            ->assertJsonPath('staff.status', 'active');

        $this->assertDatabaseHas('franchise_branch_staff', [
            'branch_id' => $branchId, 'user_id' => $employee->id,
            'role_code' => 'inventory_clerk', 'status' => 'active',
        ]);
        $this->assertDatabaseHas('business_members', [
            'business_id' => $f['business'], 'user_id' => $employee->id,
            'role_id' => $f['staffRole']->id, 'status' => 'active',
        ]);
        $this->assertFalse($employee->fresh()->hasBusinessPermission($f['business'], 'franchise.inventory.manage'));

        $nonMember = User::factory()->create();
        $this->actingAs($f['owner'], 'sanctum')->postJson($url, [
            'user_id' => $nonMember->id, 'role_code' => 'cashier',
        ])->assertUnprocessable();

        $this->actingAs($employee, 'sanctum')->postJson($url, [
            'user_id' => $employee->id, 'role_code' => 'cashier',
        ])->assertForbidden();
    }

    public function test_franchise_owner_schedules_branch_shift_and_assigned_staff_checks_in_and_out(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Attendance Branch', 'branch_code' => 'ATTEND-01',
            'address' => 'Attendance Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $staffId = DB::table('franchise_branch_staff')->insertGetId([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $startsAt = now()->subMinutes(5);
        $endsAt = now()->addHours(2);
        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId;
        $created = $this->actingAs($f['owner'], 'sanctum')->postJson($base.'/shifts', [
            'staff_id' => $staffId, 'title' => 'Morning Operations',
            'starts_at' => $startsAt->toIso8601String(),
            'ends_at' => $endsAt->toIso8601String(),
            'timezone' => 'Asia/Shanghai', 'grace_minutes' => 5,
        ])->assertCreated()->assertJsonPath('shift.status', 'scheduled');
        $shiftId = $created->json('shift.id');

        $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/shifts/'.$shiftId.'/check-in', [
            'staff_note' => 'Starting branch shift.',
        ])->assertCreated()->assertJsonPath('attendance.status', 'present');

        $attendanceId = DB::table('franchise_branch_attendances')->where('shift_id', $shiftId)->value('id');
        $this->travel(35)->minutes();
        $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/attendance/'.$attendanceId.'/check-out')
            ->assertOk()->assertJsonPath('attendance.worked_minutes', 35);

        $this->assertDatabaseHas('franchise_branch_attendances', [
            'id' => $attendanceId, 'staff_id' => $staffId, 'status' => 'present',
        ]);

        $this->actingAs($f['owner'], 'sanctum')->getJson($base.'/attendance')
            ->assertOk()->assertJsonCount(1, 'attendance.data');
        $this->actingAs($f['manager'], 'sanctum')->getJson($base.'/attendance')
            ->assertOk()->assertJsonCount(1, 'attendance.data')
            ->assertJsonPath('attendance.data.0.staff.user.id', $f['manager']->id);
        $this->actingAs($f['owner'], 'sanctum')->getJson($base.'/attendance-summary?from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString())
            ->assertOk()->assertJsonPath('totals.completed_shifts', 1)
            ->assertJsonPath('rows.0.worked_minutes', 35);
    }

    public function test_franchise_attendance_summary_can_be_exported_as_a_scoped_csv(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Export Branch', 'branch_code' => 'EXPORT-01',
            'address' => 'Export Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $staffId = DB::table('franchise_branch_staff')->insertGetId([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shiftId = DB::table('franchise_branch_shifts')->insertGetId([
            'branch_id' => $branchId, 'staff_id' => $staffId, 'title' => 'Morning',
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
            'timezone' => 'UTC', 'grace_minutes' => 5, 'status' => 'completed',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_attendances')->insert([
            'shift_id' => $shiftId, 'branch_id' => $branchId, 'staff_id' => $staffId,
            'checked_in_at' => now()->subMinutes(55), 'checked_out_at' => now()->subMinutes(20),
            'status' => 'late', 'late_minutes' => 5, 'worked_minutes' => 35,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/attendance-summary/export?from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString();
        $response = $this->actingAs($f['owner'], 'sanctum')->get($base);
        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $expected = fopen('php://temp', 'r+');
        fputcsv($expected, ['Staff ID', 'Name', 'Email', 'Role', 'Completed Shifts', 'Worked Minutes', 'Worked Hours', 'Late Minutes', 'Late Arrivals', 'Early Check-outs']);
        fputcsv($expected, [$staffId, $f['manager']->name, $f['manager']->email, 'branch_manager', 1, 35, 0.58, 5, 1, 0]);
        rewind($expected);
        $this->assertSame(stream_get_contents($expected), $response->streamedContent());
        fclose($expected);
    }

    public function test_franchise_owner_can_prepare_attendance_only_payroll_without_calculating_pay(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Payroll Branch', 'branch_code' => 'PAY-01',
            'address' => 'Payroll Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $staffId = DB::table('franchise_branch_staff')->insertGetId([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shiftId = DB::table('franchise_branch_shifts')->insertGetId([
            'branch_id' => $branchId, 'staff_id' => $staffId, 'title' => 'Monthly shift',
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
            'timezone' => 'UTC', 'grace_minutes' => 5, 'status' => 'completed',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_attendances')->insert([
            'shift_id' => $shiftId, 'branch_id' => $branchId, 'staff_id' => $staffId,
            'checked_in_at' => now()->subMinutes(55), 'checked_out_at' => now()->subMinutes(20),
            'status' => 'late', 'late_minutes' => 5, 'worked_minutes' => 35,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/payroll-runs';
        $payload = ['from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()];
        $response = $this->actingAs($f['owner'], 'sanctum')->postJson($base.'/prepare', $payload)
            ->assertCreated()
            ->assertJsonPath('payroll_run.status', 'prepared')
            ->assertJsonPath('payroll_run.staff_count', 1)
            ->assertJsonPath('payroll_run.completed_shifts', 1)
            ->assertJsonPath('payroll_run.worked_minutes', 35)
            ->assertJsonPath('staff_lines.0.staff_id', $staffId)
            ->assertJsonPath('staff_lines.0.late_minutes', 5)
            ->assertJsonPath('basis', 'Attendance-only preparation. No salary rates, currency, deductions, payroll amounts, approval of wages, or payment instructions are created.');

        $runId = $response->json('payroll_run.id');
        $this->assertDatabaseHas('franchise_branch_payroll_runs', ['id' => $runId, 'status' => 'prepared']);
        $this->assertDatabaseHas('franchise_branch_payroll_lines', ['payroll_run_id' => $runId, 'staff_id' => $staffId, 'worked_minutes' => 35]);
        $this->actingAs($f['owner'], 'sanctum')->postJson($base.'/prepare', $payload)->assertUnprocessable();
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/prepare', $payload)->assertForbidden();
    }

    public function test_branch_staff_can_request_leave_and_franchise_owner_can_review_it(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Leave Branch', 'branch_code' => 'LEAVE-01',
            'address' => 'Leave Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $staffId = DB::table('franchise_branch_staff')->insertGetId([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId;
        $request = $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/leave-requests', [
            'starts_on' => now()->addDays(3)->toDateString(),
            'ends_on' => now()->addDays(4)->toDateString(),
            'reason' => 'Personal leave request.',
        ])->assertCreated()->assertJsonPath('leave_request.status', 'pending');
        $leaveId = $request->json('leave_request.id');

        $this->actingAs($f['owner'], 'sanctum')->putJson($base.'/leave-requests/'.$leaveId.'/review', [
            'status' => 'approved', 'review_note' => 'Approved by franchise owner.',
        ])->assertOk()->assertJsonPath('leave_request.status', 'approved');

        $this->assertDatabaseHas('franchise_branch_leave_requests', [
            'id' => $leaveId, 'branch_id' => $branchId, 'staff_id' => $staffId,
            'status' => 'approved', 'reviewed_by' => $f['owner']->id,
        ]);
    }

    public function test_branch_staff_directory_is_scoped_for_managers_and_visible_to_owner(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Directory Branch', 'branch_code' => 'STAFF-DIR-01',
            'address' => 'Directory Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $employee = User::factory()->create();
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $employee->id,
            'role_id' => $f['staffRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            ['branch_id' => $branchId, 'user_id' => $f['manager']->id, 'role_code' => 'branch_manager', 'status' => 'active', 'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now()],
            ['branch_id' => $branchId, 'user_id' => $employee->id, 'role_code' => 'cashier', 'status' => 'active', 'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $url = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/staff';

        $this->actingAs($f['owner'], 'sanctum')->getJson($url)
            ->assertOk()->assertJsonCount(2, 'staff.data');
        $this->actingAs($f['manager'], 'sanctum')->getJson($url)
            ->assertOk()->assertJsonCount(1, 'staff.data')
            ->assertJsonPath('staff.data.0.user.id', $f['manager']->id);
    }

    public function test_franchise_overview_limits_branch_managers_to_their_active_assignments(): void
    {
        $f = $this->fixture();
        $assignedBranch = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Assigned Branch', 'branch_code' => 'ASSIGNED-OVERVIEW',
            'address' => 'Assigned Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $unassignedBranch = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Unassigned Branch', 'branch_code' => 'UNASSIGNED-OVERVIEW',
            'address' => 'Unassigned Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $assignedBranch, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);

        $shiftId = DB::table('franchise_branch_shifts')->insertGetId([
            'branch_id' => $assignedBranch, 'staff_id' => DB::table('franchise_branch_staff')->where('branch_id', $assignedBranch)->value('id'),
            'title' => 'Current month shift', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
            'timezone' => 'UTC', 'grace_minutes' => 5, 'status' => 'completed',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_attendances')->insert([
            'shift_id' => $shiftId, 'branch_id' => $assignedBranch,
            'staff_id' => DB::table('franchise_branch_staff')->where('branch_id', $assignedBranch)->value('id'),
            'checked_in_at' => now()->subMinutes(40), 'checked_out_at' => now()->subMinutes(5),
            'status' => 'late', 'late_minutes' => 5, 'worked_minutes' => 35,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $base = '/api/v1/businesses/'.$f['business'].'/franchise';
        $this->actingAs($f['manager'], 'sanctum')->getJson($base)
            ->assertOk()
            ->assertJsonCount(1, 'branches')
            ->assertJsonPath('branches.0.id', $assignedBranch)
            ->assertJsonPath('branches.0.completed_shifts_current_month', 1)
            ->assertJsonPath('branches.0.worked_minutes_current_month', 35)
            ->assertJsonPath('branches.0.late_arrivals_current_month', 1)
            ->assertJsonPath('is_owner', false);

        $this->actingAs($f['owner'], 'sanctum')->getJson($base)
            ->assertOk()
            ->assertJsonCount(2, 'branches')
            ->assertJsonPath('is_owner', true);

        $this->assertDatabaseHas('franchise_branches', ['id' => $unassignedBranch]);
    }

    public function test_branch_manager_cannot_create_branches_or_reassign_branch_managers(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/franchise';
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Managed Branch', 'branch_code' => 'MANAGED-01',
            'address' => 'Managed Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);

        $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/branches', [
            'branch_name' => 'Unauthorized Branch', 'branch_code' => 'UNAUTH-01',
            'city_id' => $f['city'], 'address' => 'Unauthorized Road',
        ])->assertForbidden();

        $this->actingAs($f['manager'], 'sanctum')->putJson($base.'/branches/'.$branchId.'/manager', [
            'user_id' => $f['owner']->id,
        ])->assertForbidden();

        $this->assertDatabaseCount('franchise_branches', 1);
        $this->assertDatabaseHas('franchise_branches', [
            'id' => $branchId, 'manager_id' => $f['manager']->id,
        ]);
    }

    public function test_branch_manager_stock_movements_are_confined_to_the_assigned_branch_warehouse(): void
    {
        $f = $this->fixture();
        $branchWarehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Assigned Branch WH',
            'code' => 'ASSIGNED-WH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $branchWarehouse, 'branch_name' => 'Assigned Branch',
            'branch_code' => 'ASSIGNED-01', 'address' => 'Assigned Road',
            'manager_id' => $f['manager']->id, 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $category = DB::table('categories')->insertGetId([
            'name' => 'Franchise Test', 'slug' => 'franchise-test',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = DB::table('products')->insertGetId([
            'business_id' => $f['business'], 'category_id' => $category,
            'name' => 'Branch Stock Product', 'slug' => 'branch-stock-product',
            'sku' => 'BRANCH-STOCK-001', 'currency_code' => 'CNY',
            'price' => 10, 'stock_quantity' => 10, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('warehouse_stocks')->insert([
            'warehouse_id' => $branchWarehouse, 'product_id' => $product,
            'quantity' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/inventory';
        $this->actingAs($f['manager'], 'sanctum')->getJson($base)
            ->assertOk()->assertJsonPath('warehouse.id', $branchWarehouse);

        $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/products/'.$product.'/movement', [
            'movement_type' => 'dispatch', 'quantity' => 3, 'reference' => 'BRANCH-ISSUE-001',
        ])->assertOk();
        $this->assertDatabaseHas('warehouse_stocks', ['warehouse_id' => $branchWarehouse, 'product_id' => $product, 'quantity' => 7]);
        $this->assertDatabaseHas('products', ['id' => $product, 'stock_quantity' => 7]);

        $otherWarehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Other Branch WH',
            'code' => 'OTHER-WH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $otherBranch = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $otherWarehouse, 'branch_name' => 'Other Branch',
            'branch_code' => 'OTHER-02', 'address' => 'Other Road',
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->getJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$otherBranch.'/inventory')->assertForbidden();
    }

    public function test_franchise_branch_manager_can_set_product_reorder_level_and_owner_can_review_low_stock(): void
    {
        $f = $this->fixture();
        $warehouseId = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Reorder Branch WH',
            'code' => 'REORDER-WH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $warehouseId, 'branch_name' => 'Reorder Branch',
            'branch_code' => 'REORDER-01', 'address' => 'Reorder Road',
            'manager_id' => $f['manager']->id, 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $category = DB::table('categories')->insertGetId([
            'name' => 'Reorder Test', 'slug' => 'reorder-test',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = DB::table('products')->insertGetId([
            'business_id' => $f['business'], 'category_id' => $category,
            'name' => 'Low Stock Product', 'slug' => 'low-stock-product',
            'sku' => 'LOW-001', 'currency_code' => 'CNY',
            'price' => 10, 'stock_quantity' => 4, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('warehouse_stocks')->insert([
            'warehouse_id' => $warehouseId, 'product_id' => $product,
            'quantity' => 4, 'reorder_level' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/inventory';
        $this->actingAs($f['manager'], 'sanctum')->patchJson($base.'/products/'.$product.'/reorder-level', [
            'reorder_level' => 5,
        ])->assertOk()->assertJsonPath('warehouse_stock.reorder_level', 5)
            ->assertJsonPath('warehouse_stock.quantity', 4);

        $this->assertDatabaseHas('warehouse_stocks', [
            'warehouse_id' => $warehouseId, 'product_id' => $product,
            'quantity' => 4, 'reorder_level' => 5,
        ]);

        $this->actingAs($f['owner'], 'sanctum')->getJson($base)
            ->assertOk()->assertJsonPath('warehouse.stocks.0.reorder_level', 5)
            ->assertJsonPath('warehouse.stocks.0.quantity', 4);

        $this->actingAs($f['manager'], 'sanctum')->patchJson($base.'/products/'.$product.'/reorder-level', [
            'reorder_level' => -1,
        ])->assertUnprocessable();
    }

    public function test_branch_manager_requests_replenishment_and_owner_approval_creates_warehouse_transfer(): void
    {
        $f = $this->fixture();
        $sourceWarehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Central Warehouse',
            'code' => 'CENTRAL-REPLENISH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchWarehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Branch Warehouse',
            'code' => 'BRANCH-REPLENISH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $branchWarehouse, 'branch_name' => 'Replenishment Branch',
            'branch_code' => 'REPLENISH-01', 'address' => 'Replenishment Road',
            'manager_id' => $f['manager']->id, 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $category = DB::table('categories')->insertGetId([
            'name' => 'Replenishment Test', 'slug' => 'replenishment-test',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = DB::table('products')->insertGetId([
            'business_id' => $f['business'], 'category_id' => $category,
            'name' => 'Replenishment Product', 'slug' => 'replenishment-product',
            'sku' => 'REPLENISH-001', 'currency_code' => 'CNY',
            'price' => 12, 'stock_quantity' => 3, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product, 'name' => 'Blue / Large', 'sku' => 'REPLENISH-VAR-001',
            'stock_quantity' => 0, 'is_active' => true,
        ]);
        $inventoryBase = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/inventory';
        $this->actingAs($f['manager'], 'sanctum')->getJson($inventoryBase)
            ->assertOk()->assertJsonPath('products.0.variants.0.id', $variant->id);

        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/replenishment-requests';
        $created = $this->actingAs($f['manager'], 'sanctum')->postJson($base, [
            'product_id' => $product, 'product_variant_id' => $variant->id, 'quantity' => 20, 'reason' => 'Low stock before weekend demand.',
        ])->assertCreated()->assertJsonPath('replenishment_request.status', 'pending')
            ->assertJsonPath('replenishment_request.quantity', 20)
            ->assertJsonPath('replenishment_request.variant.id', $variant->id);
        $requestId = $created->json('replenishment_request.id');

        $this->actingAs($f['manager'], 'sanctum')->putJson($base.'/'.$requestId.'/review', [
            'decision' => 'approve', 'source_warehouse_id' => $sourceWarehouse,
        ])->assertForbidden();

        $reviewed = $this->actingAs($f['owner'], 'sanctum')->putJson($base.'/'.$requestId.'/review', [
            'decision' => 'approve', 'source_warehouse_id' => $sourceWarehouse,
            'review_notes' => 'Approved for branch replenishment.',
        ])->assertOk()->assertJsonPath('replenishment_request.status', 'approved')
            ->assertJsonPath('replenishment_request.warehouse_transfer.status', 'pending');

        $transferId = $reviewed->json('replenishment_request.warehouse_transfer_id');
        $this->assertDatabaseHas('franchise_branch_replenishment_requests', [
            'id' => $requestId, 'status' => 'approved', 'warehouse_transfer_id' => $transferId,
        ]);
        $this->assertDatabaseHas('warehouse_transfers', [
            'id' => $transferId, 'from_warehouse_id' => $sourceWarehouse,
            'to_warehouse_id' => $branchWarehouse, 'product_id' => $product,
            'quantity' => 20, 'product_variant_id' => $variant->id, 'status' => 'pending',
        ]);
        $this->assertDatabaseHas('warehouse_transfer_events', [
            'warehouse_transfer_id' => $transferId,
            'event_type' => 'replenishment_approved',
            'to_status' => 'pending',
        ]);
        $this->assertDatabaseMissing('warehouse_stocks', [
            'warehouse_id' => $branchWarehouse, 'product_id' => $product,
        ]);

        $this->actingAs($f['owner'], 'sanctum')->getJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/transfers')
            ->assertOk()->assertJsonPath('data.0.id', $transferId)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.product.id', $product)
            ->assertJsonPath('data.0.to_warehouse.id', $branchWarehouse)
            ->assertJsonPath('data.0.events.0.event_type', 'replenishment_approved');
    }

    public function test_franchise_customer_checkout_routes_to_city_branch_and_reserves_warehouse_stock(): void
    {
        $f = $this->fixture();
        $warehouseId = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Yiwu Branch Warehouse',
            'code' => 'YIWU-CHECKOUT-WH', 'city' => 'Yiwu', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $warehouseId, 'branch_name' => 'Yiwu Customer Branch',
            'branch_code' => 'YIWU-CHECKOUT', 'address' => 'Central Yiwu',
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Checkout Franchise', 'slug' => 'checkout-franchise',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'business_id' => $f['business'], 'category_id' => $categoryId,
            'name' => 'Branch Routed Product', 'slug' => 'branch-routed-product',
            'sku' => 'BR-ROUTE-01', 'currency_code' => 'CNY',
            'price' => 25, 'stock_quantity' => 10, 'minimum_order_quantity' => 1,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('warehouse_stocks')->insert([
            'warehouse_id' => $warehouseId, 'product_id' => $productId,
            'quantity' => 6, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('delivery_rate_cards')->insert([
            'country_id' => $f['country'], 'city_id' => $f['city'],
            'currency_code' => 'CNY', 'base_fee' => 0, 'minimum_fee' => 0,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'user_id' => $f['owner']->id, 'recipient_name' => 'Customer',
            'phone' => '+8613800000000', 'country_id' => $f['country'], 'city_id' => $f['city'],
            'address_line_1' => 'Yiwu Central Road', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($f['owner'], 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $addressId, 'payment_method' => 'cod',
            'items' => [['product_id' => $productId, 'quantity' => 2]],
        ])->assertCreated()->assertJsonPath('items.0.franchise_branch_id', $branchId)
            ->assertJsonPath('items.0.fulfillment_warehouse_id', $warehouseId);

        $orderId = $response->json('id');
        $this->assertDatabaseHas('warehouse_stocks', [
            'warehouse_id' => $warehouseId, 'product_id' => $productId, 'quantity' => 4,
        ]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock_quantity' => 8]);
        $this->assertDatabaseHas('warehouse_movements', [
            'warehouse_id' => $warehouseId, 'product_id' => $productId,
            'movement_type' => 'dispatch', 'quantity_change' => -2,
            'reference' => 'ORDER-'.$response->json('order_number'),
        ]);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId, 'franchise_branch_id' => $branchId,
            'fulfillment_warehouse_id' => $warehouseId,
        ]);
    }

    public function test_franchise_checkout_rejects_missing_city_branch_or_insufficient_branch_stock_without_decrement(): void
    {
        $f = $this->fixture();
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'No Branch Checkout', 'slug' => 'no-branch-checkout',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'business_id' => $f['business'], 'category_id' => $categoryId,
            'name' => 'No Branch Product', 'slug' => 'no-branch-product',
            'sku' => 'NO-BRANCH-01', 'currency_code' => 'CNY',
            'price' => 20, 'stock_quantity' => 10, 'minimum_order_quantity' => 1,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('delivery_rate_cards')->insert([
            'country_id' => $f['country'], 'city_id' => $f['city'],
            'currency_code' => 'CNY', 'base_fee' => 0, 'minimum_fee' => 0,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $addressId = DB::table('customer_addresses')->insertGetId([
            'user_id' => $f['owner']->id, 'recipient_name' => 'Customer',
            'phone' => '+8613800000000', 'country_id' => $f['country'], 'city_id' => $f['city'],
            'address_line_1' => 'Yiwu Central Road', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($f['owner'], 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $addressId, 'payment_method' => 'cod',
            'items' => [['product_id' => $productId, 'quantity' => 1]],
        ])->assertUnprocessable();
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock_quantity' => 10]);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_branch_manager_submits_calculated_royalty_and_owner_independently_approves(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/franchise';
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Yiwu Central', 'branch_code' => 'YIWU-C',
            'address' => 'No. 1 Market Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $this->actingAs($f['owner'], 'sanctum')->putJson($base.'/royalty-policy', [
            'rate_basis_points' => 500, 'fixed_monthly_fee_minor' => 10000,
            'currency_code' => 'CNY', 'effective_from' => now()->startOfMonth()->toDateString(),
            'status' => 'active', 'notes' => 'Standard franchise commercial terms.',
        ])->assertOk();

        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'CH-FRANCHISE-VERIFIED-001', 'user_id' => $f['owner']->id,
            'status' => 'delivered', 'payment_status' => 'partially_refunded', 'payment_method' => 'payfast_pk',
            'currency_code' => 'CNY', 'subtotal' => 10000, 'shipping_total' => 0,
            'tax_total' => 0, 'grand_total' => 10000, 'shipping_address' => json_encode(['city_id' => $f['city']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_id' => $orderId, 'business_id' => $f['business'],
            'franchise_branch_id' => $branchId, 'product_name' => 'Verified branch order',
            'quantity' => 1, 'unit_price' => 10000, 'line_total' => 10000,
            'fulfillment_status' => 'delivered', 'fulfilled_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $attemptId = DB::table('payment_attempts')->insertGetId([
            'order_id' => $orderId, 'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'test-merchant', 'environment' => 'sandbox',
            'idempotency_key' => 'franchise-refund-attempt-001',
            'amount_minor' => 1000000, 'currency_code' => 'CNY',
            'status' => 'succeeded', 'completed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payment_refund_requests')->insert([
            'refund_number' => 'CH-REF-FRANCHISE-001', 'order_id' => $orderId,
            'payment_attempt_id' => $attemptId, 'requested_by' => $f['owner']->id,
            'amount_minor' => 200000, 'currency_code' => 'CNY',
            'status' => 'succeeded', 'idempotency_key' => 'franchise-refund-001',
            'requested_at' => now(), 'processed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $unpaidOrderId = DB::table('orders')->insertGetId([
            'order_number' => 'CH-FRANCHISE-UNPAID-001', 'user_id' => $f['owner']->id,
            'status' => 'delivered', 'payment_status' => 'unpaid', 'payment_method' => 'cod',
            'currency_code' => 'CNY', 'subtotal' => 5000, 'shipping_total' => 0,
            'tax_total' => 0, 'grand_total' => 5000, 'shipping_address' => json_encode(['city_id' => $f['city']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_id' => $unpaidOrderId, 'business_id' => $f['business'],
            'franchise_branch_id' => $branchId, 'product_name' => 'Unpaid COD order',
            'quantity' => 1, 'unit_price' => 5000, 'line_total' => 5000,
            'fulfillment_status' => 'delivered', 'fulfilled_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($f['manager'], 'sanctum')
            ->getJson($base.'/branches/'.$branchId.'/verified-sales?from='.now()->startOfMonth()->toDateString().'&to='.now()->endOfMonth()->toDateString())
            ->assertOk()
            ->assertJsonPath('summary.net_sales_minor', 800000)
            ->assertJsonPath('summary.verified_order_count', 1)
            ->assertJsonPath('summary.refunded_minor', 200000)
            ->assertJsonPath('daily.0.net_sales_minor', 800000);

        $declaration = $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/royalty-declarations', [
            'branch_id' => $branchId,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'declaration_note' => 'Verified branch sales statement submitted.',
        ])->assertCreated()->assertJsonPath('declaration.royalty_amount_minor', 50000)
            ->assertJsonPath('declaration.gross_sales_minor', 800000)
            ->assertJsonPath('declaration.verified_order_count', 1)
            ->assertJsonPath('declaration.sales_source', 'verified_orders')
            ->assertJsonPath('declaration.status', 'submitted');
        $declarationId = $declaration->json('declaration.id');
        $this->assertDatabaseHas('franchise_royalty_sales_items', [
            'declaration_id' => $declarationId, 'order_id' => $orderId,
            'line_gross_minor' => 1000000, 'allocated_refund_minor' => 200000,
            'net_sales_minor' => 800000,
        ]);

        $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/royalty-declarations/'.$declarationId.'/review', [
            'decision' => 'approved', 'review_note' => 'Reviewed and accepted.',
        ])->assertForbidden();

        $this->actingAs($f['owner'], 'sanctum')->postJson($base.'/royalty-declarations/'.$declarationId.'/review', [
            'decision' => 'approved', 'review_note' => 'Monthly statement checked and approved.',
        ])->assertOk()->assertJsonPath('declaration.status', 'approved');
        $this->assertDatabaseHas('franchise_royalty_declarations', [
            'id' => $declarationId, 'royalty_amount_minor' => 50000,
            'gross_sales_minor' => 800000, 'sales_source' => 'verified_orders',
            'verified_order_count' => 1, 'status' => 'approved', 'reviewed_by' => $f['owner']->id,
        ]);
    }

    public function test_exclusive_territory_requires_admin_approval_and_cannot_be_claimed_twice(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/franchise';
        $created = $this->actingAs($f['owner'], 'sanctum')->postJson($base.'/territories', [
            'country_id' => $f['country'], 'city_id' => $f['city'],
            'territory_name' => 'Yiwu Central Exclusive Zone',
            'area_description' => 'Central market and surrounding commercial streets.',
            'postal_codes' => ['322000', '322001'],
        ])->assertCreated()->assertJsonPath('territory.status', 'pending_review');
        $territoryId = $created->json('territory.id');

        $otherOwner = User::factory()->create();
        $otherBusiness = DB::table('businesses')->insertGetId([
            'name' => 'Second Franchise', 'slug' => 'second-franchise',
            'business_type' => 'franchise', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $otherBusiness, 'user_id' => $otherOwner->id,
            'role_id' => $f['ownerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $this->actingAs($otherOwner, 'sanctum')->postJson('/api/v1/businesses/'.$otherBusiness.'/franchise/territories', [
            'country_id' => $f['country'], 'city_id' => $f['city'],
            'territory_name' => 'Yiwu North Exclusive Zone',
        ])->assertStatus(409);

        $this->actingAs($f['admin'], 'sanctum')->postJson('/api/v1/admin/franchise-compliance/territories/'.$territoryId.'/review', [
            'decision' => 'approved', 'review_note' => 'Territory availability and exclusivity checked.',
        ])->assertOk()->assertJsonPath('territory.status', 'approved');
        $this->assertDatabaseHas('franchise_territories', [
            'id' => $territoryId, 'franchise_business_id' => $f['business'],
            'status' => 'approved', 'reviewed_by' => $f['admin']->id,
        ]);
    }

    public function test_branch_can_only_be_assigned_an_approved_territory_in_its_city(): void
    {
        $f = $this->fixture();
        $territoryId = DB::table('franchise_territories')->insertGetId([
            'franchise_business_id' => $f['business'], 'country_id' => $f['country'],
            'city_id' => $f['city'], 'territory_name' => 'Yiwu Approved Zone',
            'status' => 'approved', 'requested_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Territory Branch', 'branch_code' => 'TERR-01',
            'address' => 'Central Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/territory';
        $this->actingAs($f['owner'], 'sanctum')->putJson($base, ['territory_id' => $territoryId])
            ->assertOk()->assertJsonPath('branch.territory.id', $territoryId);
        $this->assertDatabaseHas('franchise_branches', ['id' => $branchId, 'territory_id' => $territoryId]);
    }

    public function test_compliance_documents_are_stored_privately_and_require_admin_verification(): void
    {
        Storage::fake('local');
        $f = $this->fixture();
        $response = $this->actingAs($f['owner'], 'sanctum')->postJson('/api/v1/businesses/'.$f['business'].'/franchise/compliance/documents', [
            'document_type' => 'business_license',
            'document_title' => 'Franchise Business License',
            'document_number' => 'LIC-2026-7788',
            'issued_on' => now()->subYear()->toDateString(),
            'expires_on' => now()->addYear()->toDateString(),
            'file' => UploadedFile::fake()->create('business-license.pdf', 120, 'application/pdf'),
        ])->assertCreated()->assertJsonPath('document.status', 'pending_review');
        $documentId = $response->json('document.id');
        $path = $response->json('document.file_path');
        Storage::disk('local')->assertExists($path);

        $this->actingAs($f['admin'], 'sanctum')->get('/api/v1/admin/franchise-compliance/documents/'.$documentId.'/download')
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->actingAs($f['admin'], 'sanctum')->postJson('/api/v1/admin/franchise-compliance/documents/'.$documentId.'/review', [
            'decision' => 'verified', 'review_note' => 'License details and validity independently checked.',
        ])->assertOk()->assertJsonPath('document.status', 'verified');
        $this->assertDatabaseHas('franchise_compliance_documents', [
            'id' => $documentId, 'status' => 'verified', 'reviewed_by' => $f['admin']->id,
        ]);
    }

    public function test_published_franchise_agreement_requires_owner_acceptance_and_is_single_acceptance(): void
    {
        $f = $this->fixture();
        $text = 'This franchise agreement defines the approved operating territory, brand standards, reporting duties, royalty terms, compliance obligations, intellectual property protections, termination process, and dispute resolution responsibilities for the franchise partner.';
        $published = $this->actingAs($f['admin'], 'sanctum')->postJson('/api/v1/admin/franchise-compliance/agreements/'.$f['business'], [
            'version' => '2026.1', 'title' => 'CHACHA Franchise Partner Agreement', 'agreement_text' => $text,
        ])->assertCreated()->assertJsonPath('agreement.status', 'published');
        $agreementId = $published->json('agreement.id');
        $url = '/api/v1/businesses/'.$f['business'].'/franchise/agreements/'.$agreementId.'/accept';
        $this->actingAs($f['owner'], 'sanctum')->postJson($url, [])->assertOk()
            ->assertJsonPath('agreement.accepted_by', $f['owner']->id);
        $this->postJson($url, [])->assertStatus(409);
        $this->assertDatabaseHas('franchise_agreements', [
            'id' => $agreementId, 'accepted_by' => $f['owner']->id,
        ]);
    }

    public function test_daily_compliance_reminders_notify_owner_and_branch_manager_once_per_alert_window(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Reminder Branch', 'branch_code' => 'REM-01',
            'address' => 'Reminder Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_compliance_documents')->insert([
            'franchise_business_id' => $f['business'], 'branch_id' => $branchId,
            'document_type' => 'branch_license', 'document_title' => 'Branch Operating License',
            'expires_on' => now()->addDays(5)->toDateString(),
            'file_path' => 'franchise-compliance/test/branch.pdf',
            'original_filename' => 'branch.pdf', 'mime_type' => 'application/pdf',
            'file_size' => 1000, 'status' => 'verified',
            'uploaded_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_compliance_documents')->insert([
            'franchise_business_id' => $f['business'],
            'document_type' => 'business_license', 'document_title' => 'Expired Business License',
            'expires_on' => now()->subDay()->toDateString(),
            'file_path' => 'franchise-compliance/test/expired.pdf',
            'original_filename' => 'expired.pdf', 'mime_type' => 'application/pdf',
            'file_size' => 1000, 'status' => 'verified',
            'uploaded_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('chacha:franchise-compliance-reminders')->assertExitCode(0);
        $this->artisan('chacha:franchise-compliance-reminders')->assertExitCode(0);

        $this->assertDatabaseCount('franchise_compliance_reminder_logs', 3);
        $this->assertDatabaseCount('notifications', 3);
        $notifications = DB::table('notifications')->get();
        $branchReminder = $notifications->first(fn ($row) => str_contains($row->data, 'Branch Operating License'));
        $expiredReminder = $notifications->first(fn ($row) => str_contains($row->data, 'Expired Business License'));
        $this->assertNotNull($branchReminder);
        $this->assertNotNull($expiredReminder);
        $this->assertSame('expires_7_days', json_decode($branchReminder->data, true)['alert_key']);
        $this->assertSame('expired', json_decode($expiredReminder->data, true)['alert_key']);
        $this->assertTrue($notifications->contains(fn ($row) => (int) $row->notifiable_id === (int) $f['manager']->id));
        $this->assertTrue($notifications->contains(fn ($row) => (int) $row->notifiable_id === (int) $f['owner']->id));
    }

    public function test_franchise_branch_operations_summary_combines_sales_inventory_workforce_and_replenishment(): void
    {
        $f = $this->fixture();
        $warehouseId = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Operations Branch Warehouse',
            'code' => 'OPS-WH-01', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $warehouseId, 'branch_name' => 'Operations Branch',
            'branch_code' => 'OPS-01', 'address' => 'Operations Road',
            'manager_id' => $f['manager']->id, 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $category = DB::table('categories')->insertGetId([
            'name' => 'Operations Test', 'slug' => 'operations-test',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $product = DB::table('products')->insertGetId([
            'business_id' => $f['business'], 'category_id' => $category,
            'name' => 'Operations Stock Product', 'slug' => 'operations-stock-product',
            'sku' => 'OPS-STOCK-001', 'currency_code' => 'CNY',
            'price' => 12, 'stock_quantity' => 6, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('warehouse_stocks')->insert([
            'warehouse_id' => $warehouseId, 'product_id' => $product,
            'quantity' => 6, 'reorder_level' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('franchise_branch_replenishment_requests')->insert([
            'branch_id' => $branchId, 'product_id' => $product,
            'quantity' => 20, 'status' => 'pending', 'requested_by' => $f['manager']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($f['manager'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/operations-summary?from='.now()->startOfMonth()->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('branch.code', 'OPS-01')
            ->assertJsonPath('inventory.stock_units', 6)
            ->assertJsonPath('inventory.low_stock_skus', 1)
            ->assertJsonPath('workforce.active_staff', 1)
            ->assertJsonPath('replenishment.pending_requests', 1)
            ->assertJsonPath('sales.net_sales_minor', 0);
    }

    public function test_franchise_business_cannot_access_another_franchises_branch(): void
    {
        $f = $this->fixture();
        $other = DB::table('businesses')->insertGetId([
            'name' => 'Other Franchise', 'slug' => 'other-franchise',
            'business_type' => 'franchise', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branch = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $other, 'city_id' => $f['city'],
            'branch_name' => 'Other City Branch', 'branch_code' => 'OTHER-01',
            'address' => 'Other Road', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($f['owner'], 'sanctum')->putJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branch.'/manager', [
            'user_id' => $f['manager']->id,
        ])->assertNotFound();
    }

    public function test_branch_inventory_audit_list_requires_franchise_branch_view_permission(): void
    {
        $f = $this->fixture();
        $warehouseId = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Audit Read Warehouse',
            'code' => 'AUDIT-READ-WH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $warehouseId, 'branch_name' => 'Audit Read Branch',
            'branch_code' => 'AUDIT-READ-01', 'address' => 'Audit Read Road',
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.view')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/inventory/audits')
            ->assertForbidden();
    }

    public function test_branch_inventory_audit_creation_requires_franchise_inventory_manage_permission(): void
    {
        $f = $this->fixture();
        $warehouseId = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Restricted Audit Warehouse',
            'code' => 'REST-AUDIT-WH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $warehouseId, 'branch_name' => 'Restricted Audit Branch',
            'branch_code' => 'REST-AUDIT-01', 'address' => 'Audit Road',
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.inventory.manage')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/inventory/audits', [])
            ->assertForbidden();

        $this->assertSame(0, DB::table('warehouse_stock_audits')->where('warehouse_id', $warehouseId)->count());
    }

    public function test_branch_inventory_audit_count_requires_franchise_inventory_manage_permission(): void
    {
        $f = $this->fixture();
        $warehouseId = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Audit Count Warehouse',
            'code' => 'AUDIT-COUNT-WH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $warehouseId, 'branch_name' => 'Audit Count Branch',
            'branch_code' => 'AUDIT-COUNT-01', 'address' => 'Audit Count Road',
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Audit Count Category', 'slug' => 'audit-count-category',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products')->insert([
            'business_id' => $f['business'], 'category_id' => $categoryId,
            'name' => 'Audit Count Product', 'slug' => 'audit-count-product',
            'sku' => 'AUDIT-COUNT-001', 'currency_code' => 'CNY',
            'price' => 10, 'stock_quantity' => 4, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/inventory/audits';
        $audit = $this->actingAs($f['owner'], 'sanctum')->postJson($base, [])
            ->assertCreated();
        $auditId = $audit->json('id');
        $itemId = $audit->json('items.0.id');
        $this->assertNotNull($auditId);
        $this->assertNotNull($itemId);

        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.inventory.manage')->firstOrFail()->id
        );
        $this->patchJson($base.'/'.$auditId.'/items/'.$itemId, [
            'counted_quantity' => 7,
        ])->assertForbidden();

        $this->assertNull(DB::table('warehouse_stock_audit_items')->where('id', $itemId)->value('counted_quantity'));
    }

    public function test_branch_inventory_audit_completion_requires_franchise_branch_manage_permission(): void
    {
        $f = $this->fixture();
        $warehouseId = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Audit Completion Warehouse',
            'code' => 'AUDIT-COMP-WH', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $warehouseId, 'branch_name' => 'Audit Completion Branch',
            'branch_code' => 'AUDIT-COMP-01', 'address' => 'Audit Completion Road',
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Audit Completion Category', 'slug' => 'audit-completion-category',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products')->insert([
            'business_id' => $f['business'], 'category_id' => $categoryId,
            'name' => 'Audit Completion Product', 'slug' => 'audit-completion-product',
            'sku' => 'AUDIT-COMP-001', 'currency_code' => 'CNY',
            'price' => 10, 'stock_quantity' => 4, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/inventory/audits';
        $audit = $this->actingAs($f['owner'], 'sanctum')->postJson($base, [])->assertCreated();
        $auditId = $audit->json('id');
        $itemId = $audit->json('items.0.id');
        $this->assertNotNull($auditId);
        $this->assertNotNull($itemId);

        $this->patchJson($base.'/'.$auditId.'/items/'.$itemId, [
            'counted_quantity' => 4,
        ])->assertOk();
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.manage')->firstOrFail()->id
        );

        $this->postJson($base.'/'.$auditId.'/complete', [])->assertForbidden();

        $this->assertSame('in_progress', DB::table('warehouse_stock_audits')->where('id', $auditId)->value('status'));
    }

    public function test_branch_transfer_receipt_requires_franchise_inventory_manage_permission(): void
    {
        $f = $this->fixture();
        $sourceWarehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Restricted Transfer Source',
            'code' => 'REST-TRANSFER-SRC', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchWarehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $f['business'], 'name' => 'Restricted Transfer Destination',
            'code' => 'REST-TRANSFER-DST', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'warehouse_id' => $branchWarehouse,
            'branch_name' => 'Restricted Transfer Branch', 'branch_code' => 'REST-TRANSFER-01',
            'address' => 'Restricted Transfer Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Transfer Permission Product', 'slug' => 'transfer-permission-product',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'business_id' => $f['business'], 'category_id' => $categoryId,
            'name' => 'Transfer Permission Product', 'slug' => 'transfer-permission-product',
            'sku' => 'TRANSFER-PERM-001', 'currency_code' => 'CNY',
            'price' => 10, 'stock_quantity' => 5, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $transferId = DB::table('warehouse_transfers')->insertGetId([
            'business_id' => $f['business'], 'from_warehouse_id' => $sourceWarehouse,
            'to_warehouse_id' => $branchWarehouse, 'product_id' => $productId,
            'requested_by' => $f['owner']->id, 'quantity' => 2, 'status' => 'approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.inventory.manage')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/transfers/'.$transferId.'/receive', [
                'received_quantity' => 1,
                'note' => 'Permission check must reject this request.',
            ])->assertForbidden();

        $this->assertSame(0, DB::table('warehouse_transfer_events')->count());
    }

    public function test_branch_product_movement_requires_franchise_inventory_manage_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Inventory Branch', 'branch_code' => 'REST-INV-01',
            'address' => 'Restricted Inventory Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Restricted Inventory', 'slug' => 'restricted-inventory',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'business_id' => $f['business'], 'category_id' => $categoryId,
            'name' => 'Restricted Branch Product', 'slug' => 'restricted-branch-product',
            'sku' => 'FR-REST-001', 'currency_code' => 'CNY',
            'price' => 10, 'stock_quantity' => 0, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.inventory.manage')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/inventory/products/'.$productId.'/movement', [
                'movement_type' => 'receive',
                'quantity' => 5,
                'reference' => 'RESTRICTED-BRANCH-RECEIPT',
            ])->assertForbidden();

        $this->assertSame(0, (int) DB::table('products')->where('id', $productId)->value('stock_quantity'));
        $this->assertSame(0, DB::table('warehouse_movements')->count());
    }

    public function test_franchise_business_member_without_branch_view_permission_cannot_read_franchise_workspace(): void
    {
        $f = $this->fixture();
        $permissionId = Permission::query()->where('code', 'franchise.branches.view')->value('id');
        $f['ownerRole']->permissions()->detach($permissionId);

        $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/franchise')
            ->assertForbidden();
    }

    public function test_franchise_royalty_policy_update_requires_royalties_manage_permission(): void
    {
        $f = $this->fixture();
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.royalties.manage')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->putJson('/api/v1/businesses/'.$f['business'].'/franchise/royalty-policy', [
                'rate_basis_points' => 500,
                'fixed_monthly_fee_minor' => 0,
                'currency_code' => 'CNY',
                'effective_from' => now()->toDateString(),
                'status' => 'active',
            ])->assertForbidden();

        $this->assertDatabaseMissing('franchise_royalty_policies', [
            'franchise_business_id' => $f['business'],
        ]);
    }

    public function test_franchise_royalty_declaration_submission_requires_royalties_submit_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Royalty Branch', 'branch_code' => 'ROYALTY-REST-01',
            'address' => 'Royalty Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.royalties.submit')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$f['business'].'/franchise/royalty-declarations', [
                'branch_id' => $branchId,
                'period_start' => now()->startOfMonth()->toDateString(),
                'period_end' => now()->endOfMonth()->toDateString(),
            ])->assertForbidden();

        $this->assertSame(0, DB::table('franchise_royalty_declarations')
            ->where('franchise_business_id', $f['business'])->count());
    }

    public function test_franchise_payroll_run_list_requires_branch_manage_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Payroll Branch', 'branch_code' => 'PAYROLL-REST-01',
            'address' => 'Payroll Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.manage')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/payroll-runs')
            ->assertForbidden();

        $this->assertSame(0, DB::table('franchise_branch_payroll_runs')
            ->where('branch_id', $branchId)->count());
    }

    public function test_franchise_branch_staff_list_requires_branch_view_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Staff Branch', 'branch_code' => 'STAFF-READ-01',
            'address' => 'Staff Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.view')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/staff')
            ->assertForbidden();

        $this->assertSame(0, DB::table('franchise_branch_staff')
            ->where('branch_id', $branchId)->count());
    }

    public function test_franchise_branch_attendance_list_requires_branch_view_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Attendance Branch', 'branch_code' => 'ATTEND-READ-01',
            'address' => 'Attendance Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.view')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/attendance')
            ->assertForbidden();

        $this->assertSame(0, DB::table('franchise_branch_attendances')
            ->where('branch_id', $branchId)->count());
    }

    public function test_franchise_leave_request_review_requires_branch_manage_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Leave Review Branch', 'branch_code' => 'LEAVE-REVIEW-01',
            'address' => 'Leave Review Road', 'manager_id' => $f['manager']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        DB::table('franchise_branch_staff')->insert([
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $base = '/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId;
        $request = $this->actingAs($f['manager'], 'sanctum')->postJson($base.'/leave-requests', [
            'starts_on' => now()->addDays(5)->toDateString(),
            'ends_on' => now()->addDays(6)->toDateString(),
            'reason' => 'Permission test leave.',
        ])->assertCreated();
        $leaveId = $request->json('leave_request.id');

        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.manage')->firstOrFail()->id
        );
        $this->actingAs($f['owner'], 'sanctum')
            ->putJson($base.'/leave-requests/'.$leaveId.'/review', [
                'status' => 'approved', 'review_note' => 'Must be rejected without permission.',
            ])->assertForbidden();

        $this->assertDatabaseHas('franchise_branch_leave_requests', [
            'id' => $leaveId, 'status' => 'pending',
        ]);
    }

    public function test_franchise_shift_creation_requires_branch_manage_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Shift Branch', 'branch_code' => 'SHIFT-REST-01',
            'address' => 'Shift Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $staffId = DB::table('franchise_branch_staff')->insertGetId([
            'branch_id' => $branchId, 'user_id' => $f['owner']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.manage')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/shifts', [
                'staff_id' => $staffId,
                'title' => 'Restricted Morning Shift',
                'starts_at' => now()->addDay()->setTime(9, 0)->toIso8601String(),
                'ends_at' => now()->addDay()->setTime(17, 0)->toIso8601String(),
                'timezone' => 'Asia/Shanghai',
                'grace_minutes' => 5,
            ])->assertForbidden();

        $this->assertSame(0, DB::table('franchise_branch_shifts')
            ->where('branch_id', $branchId)->count());
    }

    public function test_franchise_shift_check_in_requires_branch_view_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Check-in Branch', 'branch_code' => 'CHECKIN-REST-01',
            'address' => 'Check-in Road', 'manager_id' => $f['owner']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $staffId = DB::table('franchise_branch_staff')->insertGetId([
            'branch_id' => $branchId, 'user_id' => $f['owner']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shiftId = DB::table('franchise_branch_shifts')->insertGetId([
            'branch_id' => $branchId, 'staff_id' => $staffId,
            'title' => 'Restricted Check-in Shift',
            'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addHours(2),
            'timezone' => 'Asia/Shanghai', 'grace_minutes' => 5,
            'status' => 'scheduled', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.view')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/shifts/'.$shiftId.'/check-in', [
                'staff_note' => 'Must be denied without branch view access.',
            ])->assertForbidden();

        $this->assertSame(0, DB::table('franchise_branch_attendances')
            ->where('shift_id', $shiftId)->count());
    }

    public function test_franchise_branch_staff_assignment_requires_branch_manage_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Assignment Branch', 'branch_code' => 'STAFF-ASSIGN-REST-01',
            'address' => 'Assignment Road', 'status' => 'active',
            'created_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_members')->insert([
            'business_id' => $f['business'], 'user_id' => $f['manager']->id,
            'role_id' => $f['managerRole']->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.manage')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/staff', [
                'user_id' => $f['manager']->id,
                'role_code' => 'inventory_clerk',
            ])->assertForbidden();

        $this->assertDatabaseMissing('franchise_branch_staff', [
            'branch_id' => $branchId, 'user_id' => $f['manager']->id,
        ]);
    }

    public function test_franchise_shift_check_out_requires_branch_view_permission(): void
    {
        $f = $this->fixture();
        $branchId = DB::table('franchise_branches')->insertGetId([
            'franchise_business_id' => $f['business'], 'city_id' => $f['city'],
            'branch_name' => 'Restricted Check-out Branch', 'branch_code' => 'CHECKOUT-REST-01',
            'address' => 'Check-out Road', 'manager_id' => $f['owner']->id,
            'status' => 'active', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $staffId = DB::table('franchise_branch_staff')->insertGetId([
            'branch_id' => $branchId, 'user_id' => $f['owner']->id,
            'role_code' => 'branch_manager', 'status' => 'active',
            'assigned_by' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shiftId = DB::table('franchise_branch_shifts')->insertGetId([
            'branch_id' => $branchId, 'staff_id' => $staffId,
            'title' => 'Restricted Check-out Shift',
            'starts_at' => now()->subHours(2), 'ends_at' => now()->addHour(),
            'timezone' => 'Asia/Shanghai', 'grace_minutes' => 5,
            'status' => 'completed', 'created_by' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $attendanceId = DB::table('franchise_branch_attendances')->insertGetId([
            'shift_id' => $shiftId, 'branch_id' => $branchId, 'staff_id' => $staffId,
            'checked_in_at' => now()->subHour(), 'status' => 'present',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $f['ownerRole']->permissions()->detach(
            Permission::query()->where('code', 'franchise.branches.view')->firstOrFail()->id
        );

        $this->actingAs($f['owner'], 'sanctum')
            ->postJson('/api/v1/businesses/'.$f['business'].'/franchise/branches/'.$branchId.'/attendance/'.$attendanceId.'/check-out')
            ->assertForbidden();

        $this->assertNull(DB::table('franchise_branch_attendances')
            ->where('id', $attendanceId)->value('checked_out_at'));
    }
}

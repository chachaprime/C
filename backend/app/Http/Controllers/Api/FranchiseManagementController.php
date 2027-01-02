<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\City;
use App\Models\FranchiseBranch;
use App\Models\FranchiseBranchStaff;
use App\Models\FranchiseBranchShift;
use App\Models\FranchiseBranchAttendance;
use App\Models\FranchiseBranchLeaveRequest;
use App\Models\FranchiseBranchReplenishmentRequest;
use App\Models\WarehouseTransfer;
use App\Models\FranchiseRoyaltyDeclaration;
use App\Models\FranchiseRoyaltyPolicy;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WarehouseVariantStock;
use App\Services\Franchise\FranchiseVerifiedSalesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FranchiseManagementController extends Controller
{
    private function ensureFranchise(Business $business): void
    {
        abort_unless($business->business_type === 'franchise' && $business->status === 'active', 404);
    }

    private function ensureOwner(Request $request, Business $business): void
    {
        abort_unless($request->user()->hasBusinessRole($business->id, 'franchise'), 403, 'Only the franchise account owner can perform this action.');
    }

    private function ensureBranchAccess(Request $request, Business $business, FranchiseBranch $branch): void
    {
        $this->ensureFranchise($business);
        abort_unless((int) $branch->franchise_business_id === (int) $business->id, 404);
        if (!$request->user()->hasBusinessRole($business->id, 'franchise')) {
            abort_unless(FranchiseBranchStaff::query()->where('branch_id', $branch->id)
                ->where('user_id', $request->user()->id)->where('status', 'active')->exists(), 403);
        }
    }

    public function index(Request $request, Business $business, FranchiseVerifiedSalesService $verifiedSales): JsonResponse
    {
        $this->ensureFranchise($business);
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $branches = FranchiseBranch::query()->where('franchise_business_id', $business->id)
            ->when(!$owner, fn ($q) => $q->whereHas('staff', fn ($staff) => $staff->where('user_id', $request->user()->id)->where('status', 'active')))
            ->with(['city:id,name,country_id', 'city.country:id,name,code', 'warehouse:id,name,code,is_active', 'manager:id,name,email'])
            ->withCount('staff')->orderBy('branch_name')->get();
        $branches->each(function (FranchiseBranch $branch): void {
            $branch->setAttribute('stock_units', $branch->warehouse_id
                ? (int) DB::table('warehouse_stocks')->where('warehouse_id', $branch->warehouse_id)->sum('quantity')
                : 0);
            $branch->setAttribute('stock_products', $branch->warehouse_id
                ? (int) DB::table('warehouse_stocks')->where('warehouse_id', $branch->warehouse_id)->where('quantity', '>', 0)->count()
                : 0);
            $branch->setAttribute('approved_sales_minor', (int) FranchiseRoyaltyDeclaration::query()
                ->where('branch_id', $branch->id)->where('status', 'approved')->sum('gross_sales_minor'));
            $branch->setAttribute('approved_royalty_minor', (int) FranchiseRoyaltyDeclaration::query()
                ->where('branch_id', $branch->id)->where('status', 'approved')->sum('royalty_amount_minor'));
        });

        $attendanceByBranch = DB::table('franchise_branch_attendances')
            ->selectRaw('branch_id, COUNT(*) as completed_shifts, COALESCE(SUM(worked_minutes), 0) as worked_minutes, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as late_arrivals', ['late'])
            ->whereIn('branch_id', $branches->pluck('id'))
            ->whereNotNull('checked_in_at')->whereNotNull('checked_out_at')
            ->whereDate('checked_in_at', '>=', now()->startOfMonth()->toDateString())
            ->whereDate('checked_in_at', '<=', now()->endOfMonth()->toDateString())
            ->groupBy('branch_id')->get()->keyBy('branch_id');

        $branches->each(function (FranchiseBranch $branch) use ($attendanceByBranch): void {
            $attendance = $attendanceByBranch->get($branch->id);
            $branch->setAttribute('completed_shifts_current_month', (int) ($attendance->completed_shifts ?? 0));
            $branch->setAttribute('worked_minutes_current_month', (int) ($attendance->worked_minutes ?? 0));
            $branch->setAttribute('late_arrivals_current_month', (int) ($attendance->late_arrivals ?? 0));
        });

        $members = $owner ? DB::table('business_members as bm')->join('users', 'users.id', '=', 'bm.user_id')
            ->where('bm.business_id', $business->id)->where('bm.status', 'active')
            ->orderBy('users.name')->get(['users.id', 'users.name', 'users.email']) : collect();

        $policy = FranchiseRoyaltyPolicy::query()->where('franchise_business_id', $business->id)->first();
        $currentPeriodStart = now()->startOfMonth()->toDateString();
        $currentPeriodEnd = now()->endOfMonth()->toDateString();
        $branches->each(function (FranchiseBranch $branch) use ($verifiedSales, $policy, $currentPeriodStart, $currentPeriodEnd): void {
            $sales = $policy
                ? $verifiedSales->summarize($branch->id, $policy->currency_code, $currentPeriodStart, $currentPeriodEnd)
                : ['gross_sales_minor' => 0, 'verified_order_count' => 0];
            $branch->setAttribute('verified_sales_minor_current_month', $sales['gross_sales_minor']);
            $branch->setAttribute('verified_order_count_current_month', $sales['verified_order_count']);
        });
        $declarations = FranchiseRoyaltyDeclaration::query()->where('franchise_business_id', $business->id)
            ->when(!$owner, fn ($q) => $q->whereHas('branch.staff', fn ($staff) => $staff->where('user_id', $request->user()->id)->where('status', 'active')))
            ->with(['branch:id,branch_name,branch_code', 'declarer:id,name', 'reviewer:id,name'])
            ->latest('period_start')->limit(50)->get();

        return response()->json([
            'branches' => $branches,
            'cities' => City::query()->where('is_active', true)->with('country:id,name,code')->orderBy('name')->get(['id', 'country_id', 'name']),
            'members' => $members,
            'royalty_policy' => $policy,
            'royalty_declarations' => $declarations,
            'is_owner' => $owner,
            'summary' => [
                'branches' => $branches->count(),
                'active_branches' => $branches->where('status', 'active')->count(),
                'warehouses' => $branches->whereNotNull('warehouse_id')->count(),
                'pending_royalties' => $declarations->where('status', 'submitted')->count(),
                'verified_sales_minor_current_month' => (int) $branches->sum('verified_sales_minor_current_month'),
            ],
        ]);
    }

    public function storeBranch(Request $request, Business $business): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        $data = $request->validate([
            'branch_name' => ['required', 'string', 'max:160'],
            'branch_code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'city_id' => ['required', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
            'address' => ['required', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:40'],
            'opened_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $branch = DB::transaction(function () use ($request, $business, $data): FranchiseBranch {
            $city = City::query()->whereKey($data['city_id'])->where('is_active', true)->firstOrFail();
            $code = strtoupper($data['branch_code']);
            abort_if(FranchiseBranch::query()->where('franchise_business_id', $business->id)->where('branch_code', $code)->exists(), 422, 'Branch code already exists for this franchise.');
            $warehouse = Warehouse::query()->create([
                'business_id' => $business->id,
                'name' => $data['branch_name'].' Warehouse',
                'code' => 'FB-'.substr(hash('sha256', $code), 0, 16),
                'address' => $data['address'],
                'city' => $city->name,
                'is_active' => true,
            ]);
            $branch = FranchiseBranch::query()->create([
                'franchise_business_id' => $business->id,
                'city_id' => $city->id,
                'warehouse_id' => $warehouse->id,
                'branch_name' => $data['branch_name'],
                'branch_code' => $code,
                'address' => $data['address'],
                'phone' => $data['phone'] ?? null,
                'status' => 'active',
                'opened_on' => $data['opened_on'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            return $branch;
        });

        return response()->json(['branch' => $branch->load(['city:id,name,country_id', 'warehouse:id,name,code,is_active'])], 201);
    }

    public function assignManager(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        abort_unless((int) $branch->franchise_business_id === (int) $business->id, 404);
        $data = $request->validate(['user_id' => ['required', 'integer', Rule::exists('users', 'id')]]);

        $updated = DB::transaction(function () use ($request, $business, $branch, $data): FranchiseBranch {
            $locked = FranchiseBranch::query()->where('franchise_business_id', $business->id)->lockForUpdate()->findOrFail($branch->id);
            $user = User::query()->findOrFail($data['user_id']);
            abort_if((int) $user->id === (int) $request->user()->id || $user->hasBusinessRole($business->id, 'franchise'), 422, 'Choose a separate user who is not the franchise owner.');
            $role = Role::query()->where('code', 'franchise_branch_manager')->firstOrFail();
            DB::table('business_members')->updateOrInsert(
                ['business_id' => $business->id, 'user_id' => $user->id],
                ['role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]
            );
            if ($locked->manager_id && (int) $locked->manager_id !== (int) $user->id) {
                $previousManagerId = (int) $locked->manager_id;
                FranchiseBranchStaff::query()->where('branch_id', $locked->id)->where('user_id', $previousManagerId)->update(['status' => 'inactive']);
                $stillManagesBranch = FranchiseBranchStaff::query()->where('user_id', $previousManagerId)->where('status', 'active')->exists();
                if (!$stillManagesBranch) {
                    DB::table('user_roles')->where('user_id', $previousManagerId)->where('role_id', $role->id)->delete();
                    DB::table('business_members')->where('business_id', $business->id)->where('user_id', $previousManagerId)->where('role_id', $role->id)->update(['status' => 'inactive']);
                }
            }
            DB::table('user_roles')->insertOrIgnore([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'assigned_at' => now(),
            ]);
            FranchiseBranchStaff::query()->updateOrCreate(
                ['branch_id' => $locked->id, 'user_id' => $user->id],
                ['role_code' => 'branch_manager', 'status' => 'active', 'assigned_by' => $request->user()->id]
            );
            $locked->update(['manager_id' => $user->id]);
            return $locked->fresh(['manager:id,name,email', 'staff.user:id,name,email']);
        });

        return response()->json(['branch' => $updated]);
    }

    public function branchStaff(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $staff = FranchiseBranchStaff::query()->where('branch_id', $branch->id)
            ->when(!$owner, fn ($query) => $query->where('user_id', $request->user()->id))
            ->with(['user:id,name,email', 'assignedBy:id,name'])
            ->orderBy('role_code')->orderBy('status')->orderBy('id')
            ->paginate(50);

        return response()->json([
            'branch' => $branch->only(['id', 'branch_name', 'branch_code']),
            'staff' => $staff,
        ]);
    }

    public function branchShifts(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $query = FranchiseBranchShift::query()->where('branch_id', $branch->id)
            ->when(!$owner, function ($query) use ($request, $branch): void {
                $query->whereHas('staff', fn ($staff) => $staff->where('user_id', $request->user()->id)->where('branch_id', $branch->id));
            })
            ->with(['staff.user:id,name,email', 'attendance:id,shift_id,checked_in_at,checked_out_at,status,worked_minutes'])
            ->orderBy('starts_at');
        return response()->json([
            'branch' => $branch->only(['id', 'branch_name', 'branch_code']),
            'shifts' => $query->paginate(50),
        ]);
    }

    public function createBranchShift(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        abort_unless((int) $branch->franchise_business_id === (int) $business->id, 404);

        $data = $request->validate([
            'staff_id' => ['required', 'integer', Rule::exists('franchise_branch_staff', 'id')->where(fn ($query) => $query->where('branch_id', $branch->id)->where('status', 'active'))],
            'title' => ['required', 'string', 'max:120'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'timezone' => ['sometimes', 'timezone'],
            'grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:180'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $startsAt = Carbon::parse($data['starts_at']);
        $endsAt = Carbon::parse($data['ends_at']);
        $overlap = FranchiseBranchShift::query()->where('staff_id', $data['staff_id'])
            ->where('status', 'scheduled')->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['starts_at' => ['This employee already has an overlapping branch shift.']]);
        }

        $shift = FranchiseBranchShift::query()->create([
            'branch_id' => $branch->id,
            'staff_id' => $data['staff_id'],
            'title' => $data['title'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'timezone' => $data['timezone'] ?? config('app.timezone', 'UTC'),
            'grace_minutes' => $data['grace_minutes'] ?? 5,
            'status' => 'scheduled',
            'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['message' => 'Branch shift scheduled.', 'shift' => $shift->load('staff.user:id,name,email')], 201);
    }

    public function branchAttendanceSummary(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $records = FranchiseBranchAttendance::query()->where('branch_id', $branch->id)
            ->whereNotNull('checked_in_at')->whereNotNull('checked_out_at')
            ->whereDate('checked_in_at', '>=', $data['from'])
            ->whereDate('checked_in_at', '<=', $data['to'])
            ->when(!$owner, fn ($query) => $query->whereHas('staff', fn ($staff) => $staff->where('user_id', $request->user()->id)))
            ->with('staff.user:id,name,email')->get();

        $rows = $records->groupBy('staff_id')->map(function ($items): array {
            $staff = $items->first()->staff;
            return [
                'staff_id' => $staff->id,
                'user_id' => $staff->user_id,
                'name' => $staff->user?->name,
                'email' => $staff->user?->email,
                'role_code' => $staff->role_code,
                'completed_shifts' => $items->count(),
                'worked_minutes' => (int) $items->sum('worked_minutes'),
                'worked_hours' => round($items->sum('worked_minutes') / 60, 2),
                'late_minutes' => (int) $items->sum('late_minutes'),
                'late_arrivals' => $items->where('status', 'late')->count(),
                'early_check_outs' => $items->where('exception_code', 'early_check_out')->count(),
            ];
        })->values();

        return response()->json([
            'branch' => $branch->only(['id', 'branch_name', 'branch_code']),
            'period' => $data,
            'basis' => 'Only completed server-timestamped check-in/check-out records are included. Payroll amounts are not calculated.',
            'totals' => [
                'staff' => $rows->count(),
                'completed_shifts' => $records->count(),
                'worked_minutes' => (int) $records->sum('worked_minutes'),
                'worked_hours' => round($records->sum('worked_minutes') / 60, 2),
                'late_arrivals' => $records->where('status', 'late')->count(),
            ],
            'rows' => $rows,
        ]);
    }

    public function exportBranchAttendanceSummary(Request $request, Business $business, FranchiseBranch $branch)
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $records = FranchiseBranchAttendance::query()->where('branch_id', $branch->id)
            ->whereNotNull('checked_in_at')->whereNotNull('checked_out_at')
            ->whereDate('checked_in_at', '>=', $data['from'])
            ->whereDate('checked_in_at', '<=', $data['to'])
            ->when(!$owner, fn ($query) => $query->whereHas('staff', fn ($staff) => $staff->where('user_id', $request->user()->id)))
            ->with('staff.user:id,name,email')->get();

        $rows = $records->groupBy('staff_id')->map(function ($items): array {
            $staff = $items->first()->staff;
            return [
                $staff->id,
                $staff->user?->name ?? '',
                $staff->user?->email ?? '',
                $staff->role_code,
                $items->count(),
                (int) $items->sum('worked_minutes'),
                round($items->sum('worked_minutes') / 60, 2),
                (int) $items->sum('late_minutes'),
                $items->where('status', 'late')->count(),
                $items->where('exception_code', 'early_check_out')->count(),
            ];
        })->values();

        $filename = 'franchise-attendance-'.$branch->branch_code.'-'.$data['from'].'-'.$data['to'].'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Staff ID', 'Name', 'Email', 'Role', 'Completed Shifts', 'Worked Minutes', 'Worked Hours', 'Late Minutes', 'Late Arrivals', 'Early Check-outs']);
            foreach ($rows as $row) {
                $safe = array_map(function ($value) {
                    if (is_string($value) && preg_match('/^[=+@\\-\\t\\r]/', $value)) {
                        return "'".$value;
                    }
                    return $value;
                }, $row);
                fputcsv($output, $safe);
            }
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function branchPayrollRuns(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $this->ensureOwner($request, $business);

        $runs = DB::table('franchise_branch_payroll_runs')->where('branch_id', $branch->id)
            ->orderByDesc('period_from')->paginate(25);

        foreach ($runs as $run) {
            $run->staff_lines = DB::table('franchise_branch_payroll_lines')
                ->where('payroll_run_id', $run->id)->orderBy('staff_id')->get();
        }

        return response()->json(['payroll_runs' => $runs]);
    }

    public function prepareBranchPayroll(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $this->ensureOwner($request, $business);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) > 31) {
            throw ValidationException::withMessages(['to' => 'A payroll preparation period cannot exceed 32 calendar days.']);
        }

        $existing = DB::table('franchise_branch_payroll_runs')->where('branch_id', $branch->id)
            ->whereDate('period_from', $data['from'])->whereDate('period_to', $data['to'])->first();
        if ($existing) {
            throw ValidationException::withMessages(['period' => 'A payroll preparation already exists for this branch and period.']);
        }

        $records = FranchiseBranchAttendance::query()->where('branch_id', $branch->id)
            ->whereNotNull('checked_in_at')->whereNotNull('checked_out_at')
            ->whereDate('checked_in_at', '>=', $data['from'])
            ->whereDate('checked_in_at', '<=', $data['to'])
            ->with('staff.user:id,name,email')->get();

        $grouped = $records->groupBy('staff_id');
        $runId = DB::transaction(function () use ($branch, $data, $request, $grouped): int {
            $runId = DB::table('franchise_branch_payroll_runs')->insertGetId([
                'branch_id' => $branch->id,
                'period_from' => $data['from'],
                'period_to' => $data['to'],
                'status' => 'prepared',
                'prepared_by' => $request->user()->id,
                'notes' => $data['notes'] ?? null,
                'staff_count' => $grouped->count(),
                'completed_shifts' => $grouped->flatten(1)->count(),
                'worked_minutes' => (int) $grouped->flatten(1)->sum('worked_minutes'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($grouped as $staffId => $items) {
                $staff = $items->first()->staff;
                DB::table('franchise_branch_payroll_lines')->insert([
                    'payroll_run_id' => $runId,
                    'staff_id' => $staffId,
                    'staff_name' => $staff->user?->name ?? '',
                    'staff_email' => $staff->user?->email,
                    'role_code' => $staff->role_code,
                    'completed_shifts' => $items->count(),
                    'worked_minutes' => (int) $items->sum('worked_minutes'),
                    'late_minutes' => (int) $items->sum('late_minutes'),
                    'late_arrivals' => $items->where('status', 'late')->count(),
                    'early_check_outs' => $items->where('exception_code', 'early_check_out')->count(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $runId;
        });

        return response()->json([
            'payroll_run' => DB::table('franchise_branch_payroll_runs')->where('id', $runId)->first(),
            'staff_lines' => DB::table('franchise_branch_payroll_lines')->where('payroll_run_id', $runId)->orderBy('staff_id')->get(),
            'basis' => 'Attendance-only preparation. No salary rates, currency, deductions, payroll amounts, approval of wages, or payment instructions are created.',
        ], 201);
    }

    public function branchLeaveRequests(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $query = FranchiseBranchLeaveRequest::query()->where('branch_id', $branch->id)
            ->when(!$owner, fn ($query) => $query->whereHas('staff', fn ($staff) => $staff->where('user_id', $request->user()->id)))
            ->with(['staff.user:id,name,email', 'reviewer:id,name'])
            ->latest('starts_on');
        if ($request->filled('status')) {
            $status = $request->validate(['status' => ['required', Rule::in(['pending', 'approved', 'rejected'])]])['status'];
            $query->where('status', $status);
        }
        return response()->json(['leave_requests' => $query->paginate(50)]);
    }

    public function requestBranchLeave(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $staff = FranchiseBranchStaff::query()->where('branch_id', $branch->id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->firstOrFail();
        $data = $request->validate([
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $overlap = FranchiseBranchLeaveRequest::query()->where('staff_id', $staff->id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereDate('starts_on', '<=', $data['ends_on'])
            ->whereDate('ends_on', '>=', $data['starts_on'])->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['starts_on' => ['A pending or approved leave request already overlaps these dates.']]);
        }
        $conflict = FranchiseBranchShift::query()->where('staff_id', $staff->id)
            ->where('status', 'scheduled')
            ->whereDate('starts_at', '<=', $data['ends_on'])
            ->whereDate('ends_at', '>=', $data['starts_on'])->exists();
        if ($conflict) {
            throw ValidationException::withMessages(['starts_on' => ['You have scheduled shifts during these dates. Contact the branch owner before requesting leave.']]);
        }

        $leave = FranchiseBranchLeaveRequest::query()->create($data + [
            'branch_id' => $branch->id, 'staff_id' => $staff->id, 'status' => 'pending',
        ]);
        return response()->json(['message' => 'Leave request submitted for review.', 'leave_request' => $leave], 201);
    }

    public function reviewBranchLeave(Request $request, Business $business, FranchiseBranch $branch, FranchiseBranchLeaveRequest $leave): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        abort_unless((int) $branch->franchise_business_id === (int) $business->id && (int) $leave->branch_id === (int) $branch->id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'review_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        if ($leave->status !== 'pending') {
            throw ValidationException::withMessages(['status' => ['Only pending leave requests can be reviewed.']]);
        }
        if ($data['status'] === 'approved') {
            $conflict = FranchiseBranchShift::query()->where('staff_id', $leave->staff_id)
                ->where('status', 'scheduled')
                ->whereDate('starts_at', '<=', $leave->ends_on)
                ->whereDate('ends_at', '>=', $leave->starts_on)->exists();
            if ($conflict) {
                throw ValidationException::withMessages(['status' => ['Resolve scheduled shifts during this leave period before approving.']]);
            }
        }
        $leave->update([
            'status' => $data['status'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'review_note' => $data['review_note'] ?? null,
        ]);
        return response()->json(['message' => 'Leave request reviewed.', 'leave_request' => $leave->fresh()->load(['staff.user:id,name,email', 'reviewer:id,name'])]);
    }

    public function branchAttendance(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['sometimes', Rule::in(['present', 'late'])],
        ]);
        $query = FranchiseBranchAttendance::query()->where('branch_id', $branch->id)
            ->when(!$owner, fn ($query) => $query->whereHas('staff', fn ($staff) => $staff->where('user_id', $request->user()->id)))
            ->with(['staff.user:id,name,email', 'shift:id,title,starts_at,ends_at,timezone']);
        if (!empty($data['from'])) $query->whereDate('checked_in_at', '>=', $data['from']);
        if (!empty($data['to'])) $query->whereDate('checked_in_at', '<=', $data['to']);
        if (!empty($data['status'])) $query->where('status', $data['status']);

        return response()->json([
            'branch' => $branch->only(['id', 'branch_name', 'branch_code']),
            'attendance' => $query->latest('checked_in_at')->paginate(50),
        ]);
    }

    public function checkInBranchShift(Request $request, Business $business, FranchiseBranch $branch, FranchiseBranchShift $shift): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless((int) $shift->branch_id === (int) $branch->id, 404);
        $staff = FranchiseBranchStaff::query()->where('branch_id', $branch->id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->firstOrFail();
        abort_unless((int) $shift->staff_id === (int) $staff->id, 403);

        $data = $request->validate(['staff_note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $attendance = DB::transaction(function () use ($shift, $staff, $data): FranchiseBranchAttendance {
            $lockedShift = FranchiseBranchShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if ($lockedShift->status !== 'scheduled' || now()->lt($lockedShift->starts_at) || now()->gt($lockedShift->ends_at)) {
                throw ValidationException::withMessages(['shift' => ['Check-in is available only during an active scheduled shift.']]);
            }
            if (FranchiseBranchAttendance::query()->where('shift_id', $lockedShift->id)->exists()) {
                throw ValidationException::withMessages(['shift' => ['Attendance has already been recorded for this shift.']]);
            }
            $lateMinutes = max(0, (int) $lockedShift->starts_at->copy()->addMinutes($lockedShift->grace_minutes)->diffInMinutes(now(), false));
            return FranchiseBranchAttendance::query()->create([
                'shift_id' => $lockedShift->id,
                'branch_id' => $lockedShift->branch_id,
                'staff_id' => $staff->id,
                'checked_in_at' => now(),
                'status' => $lateMinutes > 0 ? 'late' : 'present',
                'late_minutes' => $lateMinutes,
                'staff_note' => $data['staff_note'] ?? null,
            ]);
        });

        return response()->json(['message' => 'Branch attendance check-in recorded.', 'attendance' => $attendance->load('shift:id,title,starts_at,ends_at')], 201);
    }

    public function checkOutBranchShift(Request $request, Business $business, FranchiseBranch $branch, FranchiseBranchAttendance $attendance): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless((int) $attendance->branch_id === (int) $branch->id, 404);
        $staff = FranchiseBranchStaff::query()->where('branch_id', $branch->id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->firstOrFail();
        abort_unless((int) $attendance->staff_id === (int) $staff->id, 403);

        $record = DB::transaction(function () use ($attendance): FranchiseBranchAttendance {
            $locked = FranchiseBranchAttendance::query()->whereKey($attendance->id)->lockForUpdate()->firstOrFail();
            if (!$locked->checked_in_at || $locked->checked_out_at) {
                throw ValidationException::withMessages(['attendance' => ['An active check-in is required before check-out.']]);
            }
            if (now()->lt($locked->checked_in_at)) {
                throw ValidationException::withMessages(['attendance' => ['Check-out cannot precede check-in.']]);
            }
            $locked->checked_out_at = now();
            $locked->worked_minutes = (int) $locked->checked_in_at->diffInMinutes($locked->checked_out_at);
            if ($locked->shift && now()->lt($locked->shift->ends_at)) {
                $locked->exception_code = 'early_check_out';
            }
            $locked->save();
            return $locked;
        });

        return response()->json(['message' => 'Branch attendance check-out recorded.', 'attendance' => $record->load('shift:id,title,starts_at,ends_at')]);
    }

    public function assignBranchStaff(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        abort_unless((int) $branch->franchise_business_id === (int) $business->id, 404);

        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'role_code' => ['required', Rule::in(['branch_supervisor', 'sales_associate', 'cashier', 'inventory_clerk'])],
        ]);

        $member = DB::table('business_members')
            ->where('business_id', $business->id)
            ->where('user_id', $data['user_id'])
            ->where('status', 'active')
            ->exists();
        abort_unless($member, 422, 'The employee must first be an active member of this franchise business.');
        abort_if((int) $data['user_id'] === (int) $branch->manager_id, 422, 'The branch manager is already assigned separately.');

        $staff = DB::transaction(function () use ($request, $business, $branch, $data): FranchiseBranchStaff {
            $locked = FranchiseBranch::query()->where('franchise_business_id', $business->id)
                ->lockForUpdate()->findOrFail($branch->id);
            $staffRole = Role::query()->where('code', 'franchise_branch_staff')->firstOrFail();
            DB::table('business_members')->where('business_id', $business->id)
                ->where('user_id', $data['user_id'])->where('status', 'active')
                ->update(['role_id' => $staffRole->id]);
            DB::table('user_roles')->insertOrIgnore([
                'user_id' => $data['user_id'],
                'role_id' => $staffRole->id,
                'assigned_at' => now(),
            ]);

            $record = FranchiseBranchStaff::query()->updateOrCreate(
                ['branch_id' => $locked->id, 'user_id' => $data['user_id']],
                [
                    'role_code' => $data['role_code'],
                    'status' => 'active',
                    'assigned_by' => $request->user()->id,
                ]
            );

            return $record->load('user:id,name,email');
        });

        return response()->json(['staff' => $staff], 201);
    }


    public function branchVerifiedSalesReport(Request $request, Business $business, FranchiseBranch $branch, FranchiseVerifiedSalesService $verifiedSales): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $filters = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
        ]);
        $from = $filters['from'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['to'] ?? now()->toDateString();
        abort_if(Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 366, 422, 'Sales report range cannot exceed 366 days.');
        $policy = FranchiseRoyaltyPolicy::query()->where('franchise_business_id', $business->id)->first();
        abort_unless($policy, 422, 'Configure the franchise royalty currency before requesting the verified sales report.');
        $currency = strtoupper($filters['currency_code'] ?? $policy->currency_code);
        $sales = $verifiedSales->summarize((int) $branch->id, $currency, $from, $to);
        $itemDates = DB::table('order_items')->whereIn('id', collect($sales['items'])->pluck('order_item_id'))
            ->pluck('fulfilled_at', 'id');
        $daily = collect($sales['items'])->groupBy(fn (array $item): string => Carbon::parse($itemDates[$item['order_item_id']])->toDateString())
            ->map(fn ($items, $date): array => [
                'date' => $date,
                'net_sales_minor' => (int) $items->sum('net_sales_minor'),
                'refunded_minor' => (int) $items->sum('allocated_refund_minor'),
                'gross_before_refunds_minor' => (int) $items->sum('line_gross_minor'),
                'verified_order_count' => $items->where('net_sales_minor', '>', 0)->pluck('order_id')->unique()->count(),
                'verified_item_count' => $items->count(),
            ])->sortKeys()->values();

        return response()->json([
            'branch' => ['id' => $branch->id, 'name' => $branch->branch_name, 'code' => $branch->branch_code],
            'period' => ['from' => $from, 'to' => $to, 'currency_code' => $currency],
            'summary' => [
                'net_sales_minor' => (int) $sales['gross_sales_minor'],
                'verified_order_count' => (int) $sales['verified_order_count'],
                'verified_item_count' => (int) $sales['verified_item_count'],
                'refunded_minor' => (int) collect($sales['items'])->sum('allocated_refund_minor'),
                'gross_before_refunds_minor' => (int) collect($sales['items'])->sum('line_gross_minor'),
            ],
            'daily' => $daily,
            'basis' => 'Only branch-attributed order items that are delivered and have a paid, partially refunded or refunded order payment status are included. Successful refunds are allocated proportionally across eligible branch items. COD or other unpaid orders are excluded until payment status is confirmed. Amounts are in minor currency units and no currency conversion is performed.',
        ]);
    }


    public function branchOperationsSummary(Request $request, Business $business, FranchiseBranch $branch, FranchiseVerifiedSalesService $verifiedSales): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        abort_if(Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) > 366, 422, 'Operations report range cannot exceed 366 days.');

        $policy = FranchiseRoyaltyPolicy::query()->where('franchise_business_id', $business->id)->first();
        $currency = strtoupper($policy?->currency_code ?? 'CNY');
        $sales = $verifiedSales->summarize((int) $branch->id, $currency, $data['from'], $data['to']);
        $itemDates = DB::table('order_items')->whereIn('id', collect($sales['items'])->pluck('order_item_id'))
            ->pluck('fulfilled_at', 'id');
        $dailySales = collect($sales['items'])->groupBy(fn (array $item): string => Carbon::parse($itemDates[$item['order_item_id']])->toDateString())
            ->map(fn ($items, $date): array => [
                'date' => $date,
                'net_sales_minor' => (int) $items->sum('net_sales_minor'),
                'verified_order_count' => $items->where('net_sales_minor', '>', 0)->pluck('order_id')->unique()->count(),
            ])->sortKeys()->values();

        $warehouse = $branch->warehouse_id
            ? Warehouse::query()->where('business_id', $business->id)->find($branch->warehouse_id)
            : null;
        $stock = $warehouse ? DB::table('warehouse_stocks')->where('warehouse_id', $warehouse->id) : null;
        $stockSummary = [
            'warehouse_id' => $warehouse?->id,
            'warehouse_name' => $warehouse?->name,
            'product_skus' => $stock ? (int) (clone $stock)->where('quantity', '>', 0)->count() : 0,
            'stock_units' => $stock ? (int) (clone $stock)->sum('quantity') : 0,
            'low_stock_skus' => $stock ? (int) (clone $stock)->whereColumn('quantity', '<=', 'reorder_level')->where('quantity', '>', 0)->count() : 0,
            'out_of_stock_skus' => $stock ? (int) (clone $stock)->where('quantity', '<=', 0)->count() : 0,
        ];
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $attendance = FranchiseBranchAttendance::query()->where('branch_id', $branch->id)
            ->whereNotNull('checked_in_at')->whereNotNull('checked_out_at')
            ->whereDate('checked_in_at', '>=', $data['from'])->whereDate('checked_in_at', '<=', $data['to'])
            ->when(!$owner, fn ($query) => $query->whereHas('staff', fn ($staff) => $staff->where('user_id', $request->user()->id)));
        $shift = FranchiseBranchShift::query()->where('branch_id', $branch->id)
            ->whereDate('starts_at', '>=', $data['from'])->whereDate('starts_at', '<=', $data['to'])
            ->when(!$owner, fn ($query) => $query->whereHas('staff', fn ($staff) => $staff->where('user_id', $request->user()->id)));
        $replenishment = FranchiseBranchReplenishmentRequest::query()->where('branch_id', $branch->id);

        return response()->json([
            'branch' => ['id' => $branch->id, 'name' => $branch->branch_name, 'code' => $branch->branch_code],
            'period' => $data + ['currency_code' => $currency],
            'sales' => [
                'net_sales_minor' => (int) $sales['gross_sales_minor'],
                'verified_order_count' => (int) $sales['verified_order_count'],
                'verified_item_count' => (int) $sales['verified_item_count'],
                'daily' => $dailySales,
            ],
            'inventory' => $stockSummary,
            'workforce' => [
                'active_staff' => FranchiseBranchStaff::query()->where('branch_id', $branch->id)->where('status', 'active')->when(!$owner, fn ($query) => $query->where('user_id', $request->user()->id))->count(),
                'completed_shifts' => (int) (clone $attendance)->count(),
                'worked_minutes' => (int) (clone $attendance)->sum('worked_minutes'),
                'late_arrivals' => (int) (clone $attendance)->where('status', 'late')->count(),
                'scheduled_shifts' => (int) (clone $shift)->where('status', 'scheduled')->count(),
            ],
            'replenishment' => [
                'pending_requests' => (int) (clone $replenishment)->where('status', 'pending')->count(),
                'approved_requests' => (int) (clone $replenishment)->where('status', 'approved')->count(),
                'rejected_requests' => (int) (clone $replenishment)->where('status', 'rejected')->count(),
            ],
            'basis' => 'Sales include only paid and delivered branch-attributed order items, net of successful proportional refunds. Inventory counts use warehouse_stocks product rows only; variant-level stock is not added to avoid double counting. Workforce totals include completed timestamped check-ins and check-outs in the selected period. Replenishment counts are current statuses, not historical period totals. No currency conversion or payroll calculation is performed.',
        ]);
    }

    public function branchInventory(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $warehouse = Warehouse::query()->where('business_id', $business->id)->findOrFail($branch->warehouse_id);
        $warehouse->load([
            'stocks.product:id,name,sku,stock_quantity,status',
            'variantStocks.product:id,name,sku,stock_quantity,status',
            'variantStocks.variant:id,name,sku,stock_quantity',
        ]);
        $movements = DB::table('warehouse_movements')->where('business_id', $business->id)
            ->where('warehouse_id', $warehouse->id)->latest()->limit(30)->get();
        return response()->json([
            'branch' => $branch->load('city:id,name'),
            'warehouse' => $warehouse,
            'products' => Product::query()->where('business_id', $business->id)->where('status', 'active')
                ->with(['variants' => fn ($query) => $query->where('is_active', true)->orderBy('name')->select(['id', 'product_id', 'name', 'sku', 'stock_quantity'])])
                ->orderBy('name')->get(['id', 'name', 'sku', 'stock_quantity', 'currency_code']),
            'movements' => $movements,
        ]);
    }

    public function branchInventoryAudits(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $warehouse = Warehouse::query()->where('business_id', $business->id)->findOrFail($branch->warehouse_id);
        $audits = \App\Models\WarehouseStockAudit::query()->where('warehouse_id', $warehouse->id)
            ->with(['starter:id,name', 'completer:id,name'])->withCount('items')->latest()->paginate(20);

        return response()->json(['audits' => $audits]);
    }

    public function startBranchInventoryAudit(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($request->user()->hasBusinessPermission($business->id, 'franchise.inventory.manage'), 403);
        $warehouse = Warehouse::query()->where('business_id', $business->id)->findOrFail($branch->warehouse_id);
        $request->merge(['warehouse_id' => $warehouse->id]);

        return app(WarehouseController::class)->startAudit($request, $business);
    }

    public function showBranchInventoryAudit(Request $request, Business $business, FranchiseBranch $branch, \App\Models\WarehouseStockAudit $audit): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless((int) $audit->warehouse_id === (int) $branch->warehouse_id, 404);

        return app(WarehouseController::class)->showAudit($request, $business, $audit);
    }

    public function countBranchInventoryAuditItem(Request $request, Business $business, FranchiseBranch $branch, \App\Models\WarehouseStockAudit $audit, \App\Models\WarehouseStockAuditItem $item): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($request->user()->hasBusinessPermission($business->id, 'franchise.inventory.manage'), 403);
        abort_unless((int) $audit->warehouse_id === (int) $branch->warehouse_id, 404);

        return app(WarehouseController::class)->countAuditItem($request, $business, $audit, $item);
    }

    public function completeBranchInventoryAudit(Request $request, Business $business, FranchiseBranch $branch, \App\Models\WarehouseStockAudit $audit): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $this->ensureOwner($request, $business);
        abort_unless((int) $audit->warehouse_id === (int) $branch->warehouse_id, 404);

        return app(WarehouseController::class)->completeAudit($request, $business, $audit);
    }

    public function receiveBranchTransfer(Request $request, Business $business, FranchiseBranch $branch, WarehouseTransfer $transfer, WarehouseController $warehouseController): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($branch->warehouse_id, 422, 'This branch does not have a warehouse assigned.');
        abort_unless((int) $transfer->business_id === (int) $business->id, 404);
        abort_unless((int) $transfer->to_warehouse_id === (int) $branch->warehouse_id, 404);

        return $warehouseController->receiveTransfer($request, $business, $transfer);
    }

    public function branchTransfers(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($branch->warehouse_id, 422, 'This branch does not have a warehouse assigned.');

        $transfers = WarehouseTransfer::query()
            ->where('business_id', $business->id)
            ->where(function ($query) use ($branch): void {
                $query->where('from_warehouse_id', $branch->warehouse_id)
                    ->orWhere('to_warehouse_id', $branch->warehouse_id);
            })
            ->with([
                'fromWarehouse:id,name,code',
                'toWarehouse:id,name,code',
                'product:id,name,sku',
                'variant:id,name,sku',
                'requester:id,name',
                'reviewer:id,name',
                'receiver:id,name',
                'events.actor:id,name',
            ])
            ->latest()
            ->paginate(30);

        return response()->json($transfers);
    }

    public function branchReplenishmentRequests(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $requests = FranchiseBranchReplenishmentRequest::query()
            ->where('branch_id', $branch->id)
            ->with(['product:id,name,sku', 'variant:id,name,sku', 'requester:id,name', 'reviewer:id,name', 'warehouseTransfer:id,status,from_warehouse_id,to_warehouse_id'])
            ->latest()->paginate(30);
        $warehouses = $request->user()->hasBusinessRole($business->id, 'franchise')
            ? Warehouse::query()->where('business_id', $business->id)->where('is_active', true)
                ->where('id', '<>', $branch->warehouse_id)->orderBy('name')->get(['id', 'name', 'code'])
            : collect();

        return response()->json(['requests' => $requests, 'source_warehouses' => $warehouses]);
    }

    public function createBranchReplenishmentRequest(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($request->user()->hasBusinessPermission($business->id, 'franchise.inventory.manage'), 403);
        abort_unless($branch->warehouse_id, 422, 'This branch does not have a warehouse assigned.');
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('business_id', $business->id)],
            'product_variant_id' => ['nullable', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        if (! empty($data['product_variant_id'])) {
            $variant = ProductVariant::query()->where('product_id', $data['product_id'])
                ->where('is_active', true)->find($data['product_variant_id']);
            if (! $variant) {
                throw ValidationException::withMessages([
                    'product_variant_id' => ['Select an active variant belonging to this product.'],
                ]);
            }
        }

        $duplicate = FranchiseBranchReplenishmentRequest::query()
            ->where('branch_id', $branch->id)->where('product_id', $data['product_id'])
            ->where('product_variant_id', $data['product_variant_id'] ?? null)
            ->where('status', 'pending')->exists();
        abort_if($duplicate, 422, 'A pending replenishment request already exists for this stock item.');

        $replenishment = FranchiseBranchReplenishmentRequest::query()->create([
            'branch_id' => $branch->id,
            'product_id' => $data['product_id'],
            'product_variant_id' => $data['product_variant_id'] ?? null,
            'quantity' => $data['quantity'],
            'reason' => $data['reason'] ?? null,
            'status' => 'pending',
            'requested_by' => $request->user()->id,
        ]);

        return response()->json([
            'replenishment_request' => $replenishment->load(['product:id,name,sku', 'variant:id,name,sku', 'requester:id,name']),
        ], 201);
    }

    public function reviewBranchReplenishmentRequest(Request $request, Business $business, FranchiseBranch $branch, FranchiseBranchReplenishmentRequest $replenishment): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        $this->ensureOwner($request, $business);
        abort_unless((int) $replenishment->branch_id === (int) $branch->id, 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'source_warehouse_id' => ['required_if:decision,approve', 'nullable', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'review_notes' => ['nullable', 'string', 'max:500'],
        ]);
        if (($data['decision'] ?? null) === 'approve' && (int) $data['source_warehouse_id'] === (int) $branch->warehouse_id) {
            throw ValidationException::withMessages([
                'source_warehouse_id' => ['Choose a source warehouse different from the branch warehouse.'],
            ]);
        }

        $result = DB::transaction(function () use ($request, $business, $branch, $replenishment, $data): FranchiseBranchReplenishmentRequest {
            $locked = FranchiseBranchReplenishmentRequest::query()->where('branch_id', $branch->id)
                ->lockForUpdate()->findOrFail($replenishment->id);
            if ($locked->status !== 'pending') {
                abort(422, 'Only pending replenishment requests can be reviewed.');
            }

            $transferId = null;
            if ($data['decision'] === 'approve') {
                $source = Warehouse::query()->where('business_id', $business->id)
                    ->where('is_active', true)->findOrFail($data['source_warehouse_id']);
                $destination = Warehouse::query()->where('business_id', $business->id)
                    ->findOrFail($branch->warehouse_id);
                abort_if((int) $source->id === (int) $destination->id, 422, 'Source and branch warehouses must be different.');
                $transfer = WarehouseTransfer::query()->create([
                    'business_id' => $business->id,
                    'from_warehouse_id' => $source->id,
                    'to_warehouse_id' => $destination->id,
                    'product_id' => $locked->product_id,
                    'product_variant_id' => $locked->product_variant_id,
                    'requested_by' => $request->user()->id,
                    'quantity' => $locked->quantity,
                    'status' => 'pending',
                    'reference' => 'BRANCH-REPLENISH-'.$locked->id,
                    'notes' => 'Created from branch replenishment request #'.$locked->id,
                ]);
                $transfer->events()->create([
                    'actor_id' => $request->user()->id,
                    'event_type' => 'replenishment_approved',
                    'from_status' => null,
                    'to_status' => 'pending',
                    'note' => 'Transfer created from branch replenishment request #'.$locked->id.'. Awaiting warehouse approval.',
                    'metadata' => ['replenishment_request_id' => $locked->id],
                ]);
                $transferId = $transfer->id;
            }

            $locked->update([
                'status' => $data['decision'] === 'approve' ? 'approved' : 'rejected',
                'reviewed_by' => $request->user()->id,
                'review_notes' => $data['review_notes'] ?? null,
                'reviewed_at' => now(),
                'warehouse_transfer_id' => $transferId,
            ]);

            return $locked->fresh()->load(['product:id,name,sku', 'variant:id,name,sku', 'requester:id,name', 'reviewer:id,name', 'warehouseTransfer']);
        });

        return response()->json([
            'replenishment_request' => $result,
            'message' => $data['decision'] === 'approve'
                ? 'Approved. A pending warehouse transfer has been created and must be processed through transfer review.'
                : 'Replenishment request rejected.',
        ]);
    }

    public function updateBranchProductReorderLevel(Request $request, Business $business, FranchiseBranch $branch, Product $product): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($request->user()->hasBusinessPermission($business->id, 'franchise.inventory.manage'), 403);
        abort_unless((int) $product->business_id === (int) $business->id, 404);
        $data = $request->validate(['reorder_level' => ['required', 'integer', 'min:0', 'max:4294967295']]);
        $warehouse = Warehouse::query()->where('business_id', $business->id)->findOrFail($branch->warehouse_id);

        $stock = DB::transaction(function () use ($warehouse, $product, $data) {
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $row = WarehouseStock::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'product_id' => $product->id],
                ['quantity' => 0, 'reorder_level' => 0]
            );
            $row = WarehouseStock::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            $row->update(['reorder_level' => $data['reorder_level']]);

            return $row->fresh()->load('product:id,name,sku');
        });

        return response()->json(['warehouse_stock' => $stock]);
    }

    public function updateBranchVariantReorderLevel(Request $request, Business $business, FranchiseBranch $branch, Product $product, ProductVariant $variant): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($request->user()->hasBusinessPermission($business->id, 'franchise.inventory.manage'), 403);
        abort_unless((int) $product->business_id === (int) $business->id, 404);
        abort_unless((int) $variant->product_id === (int) $product->id && $variant->is_active, 404);
        $data = $request->validate(['reorder_level' => ['required', 'integer', 'min:0', 'max:4294967295']]);
        $warehouse = Warehouse::query()->where('business_id', $business->id)->findOrFail($branch->warehouse_id);

        $stock = DB::transaction(function () use ($warehouse, $product, $variant, $data) {
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $row = WarehouseVariantStock::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'product_variant_id' => $variant->id],
                ['quantity' => 0, 'reorder_level' => 0]
            );
            $row = WarehouseVariantStock::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            $row->update(['reorder_level' => $data['reorder_level']]);

            return $row->fresh()->load(['product:id,name,sku', 'variant:id,name,sku']);
        });

        return response()->json(['warehouse_stock' => $stock]);
    }

    public function moveBranchProduct(Request $request, Business $business, FranchiseBranch $branch, Product $product): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($request->user()->hasBusinessPermission($business->id, 'franchise.inventory.manage'), 403);
        abort_unless((int) $product->business_id === (int) $business->id, 404);
        $warehouse = Warehouse::query()->where('business_id', $business->id)->findOrFail($branch->warehouse_id);
        return app(WarehouseController::class)->move($request, $business, $warehouse, $product);
    }

    public function moveBranchVariant(Request $request, Business $business, FranchiseBranch $branch, Product $product, ProductVariant $variant): JsonResponse
    {
        $this->ensureBranchAccess($request, $business, $branch);
        abort_unless($request->user()->hasBusinessPermission($business->id, 'franchise.inventory.manage'), 403);
        abort_unless((int) $product->business_id === (int) $business->id, 404);
        abort_unless((int) $variant->product_id === (int) $product->id, 404);
        $warehouse = Warehouse::query()->where('business_id', $business->id)->findOrFail($branch->warehouse_id);
        return app(WarehouseController::class)->moveVariant($request, $business, $warehouse, $product, $variant);
    }

    public function updateRoyaltyPolicy(Request $request, Business $business): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        $data = $request->validate([
            'rate_basis_points' => ['required', 'integer', 'min:0', 'max:10000'],
            'fixed_monthly_fee_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'currency_code' => ['required', 'string', 'size:3'],
            'effective_from' => ['required', 'date'],
            'status' => ['required', Rule::in(['active', 'paused'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $policy = FranchiseRoyaltyPolicy::query()->updateOrCreate(
            ['franchise_business_id' => $business->id],
            [...$data, 'currency_code' => strtoupper($data['currency_code']), 'updated_by' => $request->user()->id]
        );
        return response()->json(['royalty_policy' => $policy]);
    }

    public function storeRoyaltyDeclaration(Request $request, Business $business, FranchiseVerifiedSalesService $verifiedSales): JsonResponse
    {
        $this->ensureFranchise($business);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', Rule::exists('franchise_branches', 'id')->where('franchise_business_id', $business->id)->where('status', 'active')],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'declaration_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $periodStart = Carbon::parse($data['period_start']);
        $periodEnd = Carbon::parse($data['period_end']);
        abort_unless($periodStart->isStartOfMonth() && $periodEnd->isLastOfMonth()
            && $periodStart->format('Y-m') === $periodEnd->format('Y-m'), 422,
            'Royalty declarations must cover one complete calendar month.');
        $branch = FranchiseBranch::query()->where('franchise_business_id', $business->id)->findOrFail($data['branch_id']);
        $this->ensureBranchAccess($request, $business, $branch);
        abort_if(FranchiseRoyaltyDeclaration::query()->where('branch_id', $branch->id)
            ->whereDate('period_start', $data['period_start'])->whereDate('period_end', $data['period_end'])->exists(),
            409, 'A royalty declaration already exists for this branch and month.');
        $policy = FranchiseRoyaltyPolicy::query()->where('franchise_business_id', $business->id)->where('status', 'active')
            ->whereDate('effective_from', '<=', $data['period_start'])->firstOrFail();
        $sales = $verifiedSales->summarize(
            $branch->id,
            $policy->currency_code,
            $data['period_start'],
            $data['period_end'],
        );
        $grossSalesMinor = (int) $sales['gross_sales_minor'];
        $rate = (int) $policy->rate_basis_points;
        $percentageFee = intdiv(($grossSalesMinor * $rate) + 5000, 10000);
        $royalty = $percentageFee + (int) $policy->fixed_monthly_fee_minor;
        abort_if($royalty > 999999999999, 422, 'Calculated royalty exceeds the supported amount.');

        $declaration = DB::transaction(function () use ($request, $business, $branch, $data, $policy, $sales, $grossSalesMinor, $rate, $royalty): FranchiseRoyaltyDeclaration {
            $created = FranchiseRoyaltyDeclaration::query()->create([
                'franchise_business_id' => $business->id,
                'branch_id' => $branch->id,
                'period_start' => $data['period_start'],
                'period_end' => $data['period_end'],
                'currency_code' => $policy->currency_code,
                'gross_sales_minor' => $grossSalesMinor,
                'sales_source' => 'verified_orders',
                'verified_order_count' => $sales['verified_order_count'],
                'sales_calculated_at' => now(),
                'rate_basis_points' => $rate,
                'fixed_fee_minor' => $policy->fixed_monthly_fee_minor,
                'royalty_amount_minor' => $royalty,
                'status' => 'submitted',
                'declaration_note' => $data['declaration_note'] ?? null,
                'declared_by' => $request->user()->id,
            ]);

            if ($sales['items'] !== []) {
                $now = now();
                DB::table('franchise_royalty_sales_items')->insert(array_map(
                    fn (array $item): array => $item + [
                        'declaration_id' => $created->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    $sales['items'],
                ));
            }

            return $created;
        });

        return response()->json(['declaration' => $declaration->load(['branch:id,branch_name,branch_code'])], 201);
    }

    public function reviewRoyaltyDeclaration(Request $request, Business $business, FranchiseRoyaltyDeclaration $declaration): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        abort_unless((int) $declaration->franchise_business_id === (int) $business->id, 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'review_note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $updated = DB::transaction(function () use ($request, $business, $declaration, $data): FranchiseRoyaltyDeclaration {
            $locked = FranchiseRoyaltyDeclaration::query()->where('franchise_business_id', $business->id)->lockForUpdate()->findOrFail($declaration->id);
            abort_unless($locked->status === 'submitted', 409, 'Only submitted royalty declarations can be reviewed.');
            abort_if((int) $locked->declared_by === (int) $request->user()->id, 403, 'The declarer cannot review their own royalty declaration.');
            $locked->update([
                'status' => $data['decision'],
                'review_note' => $data['review_note'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
            return $locked->fresh(['branch:id,branch_name,branch_code', 'declarer:id,name', 'reviewer:id,name']);
        });
        return response()->json(['declaration' => $updated]);
    }
}

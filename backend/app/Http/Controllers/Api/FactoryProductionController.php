<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductionMaterial;
use App\Models\ProductionMaterialMovement;
use App\Models\ProductionWorkOrder;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockBatch;
use App\Models\WarehouseStockAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FactoryProductionController extends Controller
{
    public function dashboard(Business $business): JsonResponse
    {
        $orders = ProductionWorkOrder::query()->where('business_id', $business->id);
        $materials = ProductionMaterial::query()->where('business_id', $business->id);

        return response()->json([
            'work_orders' => (clone $orders)->count(),
            'active_work_orders' => (clone $orders)->whereIn('status', ['planned', 'in_progress', 'quality_check'])->count(),
            'completed_work_orders' => (clone $orders)->where('status', 'completed')->count(),
            'materials' => (clone $materials)->count(),
            'low_stock_materials' => (clone $materials)->whereColumn('on_hand_quantity', '<=', 'reorder_level')->count(),
            'recent_work_orders' => (clone $orders)->with('product:id,name,sku')->latest()->limit(8)->get(),
        ]);
    }

    public function analytics(Business $business): JsonResponse
    {
        $orders = ProductionWorkOrder::query()->where('business_id', $business->id);
        $materials = ProductionMaterial::query()->where('business_id', $business->id);
        $statusCounts = (clone $orders)->select('status')->selectRaw('COUNT(*) as total')
            ->groupBy('status')->pluck('total', 'status');
        $qualityCounts = (clone $orders)->whereIn('status', ['quality_check', 'completed'])
            ->select('quality_status')->selectRaw('COUNT(*) as total')
            ->groupBy('quality_status')->pluck('total', 'quality_status');
        $completed = (clone $orders)->where('status', 'completed');
        $plannedTotal = (int) (clone $completed)->sum('planned_quantity');
        $completedTotal = (int) (clone $completed)->sum('completed_quantity');
        $receivedTotal = (int) (clone $completed)->sum('warehouse_received_quantity');
        $materialUsage = DB::table('production_material_movements as movements')
            ->join('production_materials as materials', 'materials.id', '=', 'movements.production_material_id')
            ->where('movements.business_id', $business->id)
            ->where('movements.movement_type', 'work_order_issue')
            ->select('materials.material_code', 'materials.name', 'materials.unit')
            ->selectRaw('SUM(movements.quantity_change) as issued_quantity')
            ->selectRaw('COUNT(DISTINCT movements.work_order_id) as work_orders')
            ->groupBy('materials.id', 'materials.material_code', 'materials.name', 'materials.unit')
            ->orderByDesc('issued_quantity')->limit(10)->get()
            ->map(fn ($row): array => [
                'material_code' => $row->material_code,
                'name' => $row->name,
                'unit' => $row->unit,
                'issued_quantity' => (int) $row->issued_quantity,
                'work_orders' => (int) $row->work_orders,
            ])->values();
        $monthlyOutput = (clone $completed)->whereNotNull('completed_at')
            ->where('completed_at', '>=', now()->subMonths(5)->startOfMonth())
            ->get(['completed_at', 'planned_quantity', 'completed_quantity'])
            ->groupBy(fn (ProductionWorkOrder $order): string => $order->completed_at->format('Y-m'))
            ->map(fn ($rows, string $month): array => [
                'month' => $month,
                'work_orders' => $rows->count(),
                'planned_quantity' => (int) $rows->sum('planned_quantity'),
                'completed_quantity' => (int) $rows->sum('completed_quantity'),
            ])->values();
        $costTotals = DB::table('production_work_order_costs')
            ->where('business_id', $business->id)
            ->select('currency_code', 'cost_category')
            ->selectRaw('SUM(amount) as total_amount')
            ->selectRaw('COUNT(*) as entries')
            ->groupBy('currency_code', 'cost_category')
            ->orderBy('currency_code')->orderBy('cost_category')->get()
            ->map(fn ($row): array => [
                'currency_code' => $row->currency_code,
                'cost_category' => $row->cost_category,
                'total_amount' => number_format((float) $row->total_amount, 2, '.', ''),
                'entries' => (int) $row->entries,
            ])->sortBy(fn (array $row): string => $row['currency_code'].'-'.$row['cost_category'])->values();
        $costByCurrency = $costTotals->groupBy('currency_code')->map(fn ($rows, string $currency): array => [
            'currency_code' => $currency,
            'total_amount' => number_format((float) $rows->sum(fn (array $row): float => (float) $row['total_amount']), 2, '.', ''),
        ])->sortBy('currency_code')->values();
        $overdue = (clone $orders)->whereIn('status', ['planned', 'in_progress', 'quality_check'])
            ->whereNotNull('planned_finish_at')->whereDate('planned_finish_at', '<', today())->count();

        return response()->json([
            'summary' => [
                'work_orders' => (int) $statusCounts->sum(),
                'draft' => (int) ($statusCounts['draft'] ?? 0),
                'planned' => (int) ($statusCounts['planned'] ?? 0),
                'in_progress' => (int) ($statusCounts['in_progress'] ?? 0),
                'quality_check' => (int) ($statusCounts['quality_check'] ?? 0),
                'completed' => (int) ($statusCounts['completed'] ?? 0),
                'cancelled' => (int) ($statusCounts['cancelled'] ?? 0),
                'overdue_active_orders' => $overdue,
                'materials' => (int) (clone $materials)->count(),
                'low_stock_materials' => (int) (clone $materials)->whereColumn('on_hand_quantity', '<=', 'reorder_level')->count(),
                'planned_output' => $plannedTotal,
                'completed_output' => $completedTotal,
                'warehouse_received_output' => $receivedTotal,
                'production_completion_rate' => $plannedTotal > 0 ? round(($completedTotal / $plannedTotal) * 100, 1) : null,
            ],
            'quality_statuses' => $qualityCounts,
            'monthly_output' => $monthlyOutput,
            'top_material_consumption' => $materialUsage,
            'production_costs_by_currency' => $costByCurrency,
            'production_costs_by_category' => $costTotals,
        ]);
    }

    public function materials(Request $request, Business $business): JsonResponse
    {
        $rows = ProductionMaterial::query()->where('business_id', $business->id)
            ->when($request->query('search'), fn ($q, $term) => $q->where(fn ($n) => $n->where('name', 'like', "%{$term}%")->orWhere('material_code', 'like', "%{$term}%")))
            ->orderBy('name')->paginate(min((int) $request->query('per_page', 30), 100));

        return response()->json($rows);
    }

    public function storeMaterial(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'material_code' => ['required', 'string', 'max:64', Rule::unique('production_materials')->where('business_id', $business->id)],
            'name' => ['required', 'string', 'max:180'],
            'unit' => ['required', 'string', 'max:24'],
            'reorder_level' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
            'on_hand_quantity' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
        ]);
        $material = ProductionMaterial::query()->create(['business_id' => $business->id, ...$data]);
        return response()->json($material, 201);
    }

    public function workOrders(Request $request, Business $business): JsonResponse
    {
        return response()->json(ProductionWorkOrder::query()->where('business_id', $business->id)
            ->with(['product:id,name,sku', 'materials.material:id,material_code,name,unit', 'costs', 'machineAssignments.machine:id,machine_code,name,capacity_per_hour,capacity_unit'])
            ->latest()->paginate(min((int) $request->query('per_page', 20), 100)));
    }

    public function storeWorkOrder(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('business_id', $business->id)],
            'work_order_number' => ['required', 'string', 'max:64', 'unique:production_work_orders,work_order_number'],
            'planned_quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'planned_start_at' => ['nullable', 'date'],
            'planned_finish_at' => ['nullable', 'date', 'after_or_equal:planned_start_at'],
            'production_notes' => ['nullable', 'string', 'max:5000'],
            'materials' => ['sometimes', 'array', 'max:100'],
            'materials.*.production_material_id' => ['required', 'integer', 'distinct'],
            'materials.*.required_quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ]);

        $order = DB::transaction(function () use ($business, $request, $data): ProductionWorkOrder {
            $order = ProductionWorkOrder::query()->create([
                'business_id' => $business->id,
                'product_id' => $data['product_id'],
                'work_order_number' => $data['work_order_number'],
                'planned_quantity' => $data['planned_quantity'],
                'status' => 'draft',
                'quality_status' => 'not_inspected',
                'planned_start_at' => $data['planned_start_at'] ?? null,
                'planned_finish_at' => $data['planned_finish_at'] ?? null,
                'production_notes' => $data['production_notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['materials'] ?? [] as $line) {
                $material = ProductionMaterial::query()->where('business_id', $business->id)->findOrFail($line['production_material_id']);
                $order->materials()->create([
                    'production_material_id' => $material->id,
                    'required_quantity' => $line['required_quantity'],
                ]);
            }

            return $order->load(['product:id,name,sku', 'materials.material:id,material_code,name,unit']);
        });

        return response()->json($order, 201);
    }


    public function moveMaterial(Request $request, Business $business, ProductionMaterial $material): JsonResponse
    {
        abort_unless((int) $material->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'movement_type' => ['required', Rule::in(['receive', 'issue', 'adjust'])],
            'quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($data['movement_type'] !== 'adjust' && $data['quantity'] < 1) {
            return response()->json(['message' => 'Quantity must be at least one for receive or issue.'], 422);
        }

        $result = DB::transaction(function () use ($request, $business, $material, $data): array {
            $locked = ProductionMaterial::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($material->id);
            $before = (int) $locked->on_hand_quantity;
            $after = match ($data['movement_type']) {
                'receive' => $before + (int) $data['quantity'],
                'issue' => $before - (int) $data['quantity'],
                default => (int) $data['quantity'],
            };
            abort_if($after < 0, 422, 'Insufficient raw material stock.');
            abort_if($after > 4294967295, 422, 'Material stock exceeds the supported limit.');
            $locked->update(['on_hand_quantity' => $after]);
            $movement = ProductionMaterialMovement::query()->create([
                'business_id' => $business->id,
                'production_material_id' => $locked->id,
                'user_id' => $request->user()->id,
                'movement_type' => $data['movement_type'],
                'quantity_change' => abs($after - $before),
                'quantity_before' => $before,
                'quantity_after' => $after,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            return ['material' => $locked->fresh(), 'movement' => $movement];
        });

        return response()->json($result);
    }

    public function issueWorkOrderMaterials(Request $request, Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $order = DB::transaction(function () use ($request, $business, $workOrder): ProductionWorkOrder {
            $lockedOrder = ProductionWorkOrder::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($workOrder->id);
            abort_unless($lockedOrder->status === 'planned', 422, 'Only planned work orders can issue raw materials.');
            $lines = $lockedOrder->materials()->orderBy('production_material_id')->lockForUpdate()->get();
            foreach ($lines as $line) {
                $material = ProductionMaterial::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($line->production_material_id);
                $remaining = (int) $line->required_quantity - (int) $line->issued_quantity;
                if ($remaining < 0) {
                    abort(422, 'Issued material quantity exceeds the work order requirement.');
                }
                if ($remaining === 0) {
                    continue;
                }
                abort_if((int) $material->on_hand_quantity < $remaining, 422, 'Insufficient raw material stock for '.$material->material_code.'.');
                $before = (int) $material->on_hand_quantity;
                $after = $before - $remaining;
                $material->update(['on_hand_quantity' => $after]);
                $line->update(['issued_quantity' => (int) $line->issued_quantity + $remaining]);
                ProductionMaterialMovement::query()->create([
                    'business_id' => $business->id,
                    'production_material_id' => $material->id,
                    'work_order_id' => $lockedOrder->id,
                    'user_id' => $request->user()->id,
                    'movement_type' => 'work_order_issue',
                    'quantity_change' => $remaining,
                    'quantity_before' => $before,
                    'quantity_after' => $after,
                    'reference' => $lockedOrder->work_order_number,
                    'notes' => 'Raw material issued to production work order.',
                ]);
            }
            $lockedOrder->update(['status' => 'in_progress', 'started_at' => now(), 'updated_by' => $request->user()->id]);
            return $lockedOrder->fresh(['product:id,name,sku', 'materials.material:id,material_code,name,unit']);
        });

        return response()->json($order);
    }


    public function workforce(Business $business): JsonResponse
    {
        $members = \App\Models\FactoryWorkforceMember::query()
            ->where('business_id', $business->id)
            ->withCount(['shifts as upcoming_shifts_count' => fn ($query) => $query
                ->where('status', 'scheduled')->where('ends_at', '>=', now())])
            ->orderBy('full_name')->get();
        $shifts = \App\Models\FactoryWorkforceShift::query()
            ->where('business_id', $business->id)
            ->where('ends_at', '>=', now())
            ->where('status', 'scheduled')
            ->with(['member:id,employee_code,full_name,job_title', 'workOrder:id,work_order_number'])
            ->orderBy('starts_at')->limit(200)->get();

        return response()->json([
            'members' => $members,
            'shifts' => $shifts,
            'summary' => [
                'total_members' => $members->count(),
                'active_members' => $members->where('status', 'active')->count(),
                'scheduled_shifts' => $shifts->count(),
            ],
        ]);
    }

    public function storeWorkforceMember(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'employee_code' => ['required', 'string', 'max:64', Rule::unique('factory_workforce_members', 'employee_code')->where('business_id', $business->id)],
            'full_name' => ['required', 'string', 'max:180'],
            'job_title' => ['required', 'string', 'max:120'],
            'primary_skill' => ['nullable', 'string', 'max:120'],
            'hourly_rate' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'pay_currency_code' => ['sometimes', 'string', 'size:3', 'alpha'],
            'status' => ['sometimes', Rule::in(['active', 'on_leave', 'inactive'])],
            'joined_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $member = \App\Models\FactoryWorkforceMember::query()->create([
            ...$data,
            'business_id' => $business->id,
            'status' => $data['status'] ?? 'active',
        ]);

        return response()->json($member, 201);
    }

    public function assignWorkforceShift(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'workforce_member_id' => ['required', 'integer', Rule::exists('factory_workforce_members', 'id')->where('business_id', $business->id)],
            'work_order_id' => ['nullable', 'integer', Rule::exists('production_work_orders', 'id')->where('business_id', $business->id)],
            'shift_name' => ['required', 'string', 'max:80'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'break_minutes' => ['sometimes', 'integer', 'min:0', 'max:240'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $shift = DB::transaction(function () use ($request, $business, $data) {
            $member = \App\Models\FactoryWorkforceMember::query()
                ->where('business_id', $business->id)->lockForUpdate()->findOrFail($data['workforce_member_id']);
            abort_unless($member->status === 'active', 422, 'Only active workforce members can be scheduled.');
            $start = \Illuminate\Support\Carbon::parse($data['starts_at']);
            $end = \Illuminate\Support\Carbon::parse($data['ends_at']);
            abort_if($start->diffInMinutes($end) <= (int) ($data['break_minutes'] ?? 0), 422, 'The shift must be longer than its break duration.');

            $leaveConflict = \App\Models\FactoryWorkforceLeaveRequest::query()
                ->where('workforce_member_id', $member->id)->where('status', 'approved')
                ->whereDate('starts_on', '<=', $end->toDateString())
                ->whereDate('ends_on', '>=', $start->toDateString())->exists();
            abort_if($leaveConflict, 422, 'This employee has approved leave during the requested shift.');

            $overlap = \App\Models\FactoryWorkforceShift::query()
                ->where('workforce_member_id', $member->id)
                ->where('status', '!=', 'cancelled')
                ->where('starts_at', '<', $data['ends_at'])
                ->where('ends_at', '>', $data['starts_at'])
                ->exists();
            abort_if($overlap, 422, 'This workforce member already has an overlapping shift.');

            if (!empty($data['work_order_id'])) {
                $order = ProductionWorkOrder::query()->where('business_id', $business->id)->findOrFail($data['work_order_id']);
                abort_if(in_array($order->status, ['completed', 'cancelled'], true), 422, 'A completed or cancelled work order cannot receive a workforce shift.');
            }

            return \App\Models\FactoryWorkforceShift::query()->create([
                ...$data,
                'business_id' => $business->id,
                'created_by' => $request->user()->id,
            ])->load(['member:id,employee_code,full_name,job_title', 'workOrder:id,work_order_number']);
        }, attempts: 3);

        return response()->json($shift, 201);
    }

    public function workforceAttendance(Business $business): JsonResponse
    {
        $rows = \App\Models\FactoryWorkforceAttendance::query()->where('business_id', $business->id)
            ->whereDate('attendance_date', '>=', today()->subDays(30))
            ->with('member:id,employee_code,full_name,job_title')
            ->orderByDesc('attendance_date')->orderBy('workforce_member_id')->limit(500)->get();
        $leaves = \App\Models\FactoryWorkforceLeaveRequest::query()->where('business_id', $business->id)
            ->with('member:id,employee_code,full_name')->orderByDesc('starts_on')->limit(200)->get();

        return response()->json([
            'attendance' => $rows,
            'leave_requests' => $leaves,
            'summary' => [
                'present_today' => $rows->where('attendance_date', today()->toDateString())->where('status', 'present')->count(),
                'late_today' => $rows->where('attendance_date', today()->toDateString())->where('status', 'late')->count(),
                'pending_leave_requests' => $leaves->where('status', 'pending')->count(),
            ],
        ]);
    }

    public function workforcePerformance(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['nullable', 'date', 'before_or_equal:today'],
            'end_date' => ['nullable', 'date', 'before_or_equal:today', 'after_or_equal:start_date'],
        ]);
        $endDate = $data['end_date'] ?? today()->toDateString();
        $startDate = $data['start_date'] ?? today()->startOfMonth()->toDateString();
        abort_if(\Illuminate\Support\Carbon::parse($startDate)->diffInDays(\Illuminate\Support\Carbon::parse($endDate)) > 90, 422, 'Performance periods cannot exceed 91 calendar days.');

        $members = \App\Models\FactoryWorkforceMember::query()->where('business_id', $business->id)->orderBy('full_name')->get();
        $attendance = \App\Models\FactoryWorkforceAttendance::query()->where('business_id', $business->id)
            ->whereDate('attendance_date', '>=', $startDate)->whereDate('attendance_date', '<=', $endDate)->get()->groupBy('workforce_member_id');
        $shifts = \App\Models\FactoryWorkforceShift::query()->where('business_id', $business->id)
            ->where('status', '!=', 'cancelled')->whereDate('starts_at', '<=', $endDate)
            ->whereDate('ends_at', '>=', $startDate)->get()->groupBy('workforce_member_id');

        $rows = $members->map(function ($member) use ($attendance, $shifts): array {
            $records = $attendance->get($member->id, collect());
            $memberShifts = $shifts->get($member->id, collect());
            $breakMinutesByDate = $memberShifts->groupBy(fn ($shift): string => $shift->starts_at->toDateString())
                ->map(fn ($dayShifts): int => (int) $dayShifts->sum('break_minutes'));
            $workedMinutes = $records->filter(fn ($row) => $row->check_in_at && $row->check_out_at)
                ->sum(function ($row) use ($breakMinutesByDate): int {
                    $elapsed = $row->check_in_at->diffInMinutes($row->check_out_at);
                    $break = (int) ($breakMinutesByDate[$row->attendance_date->toDateString()] ?? 0);
                    return max(0, $elapsed - $break);
                });
            $plannedMinutes = $memberShifts->sum(fn ($shift) => max(0, $shift->starts_at->diffInMinutes($shift->ends_at) - (int) $shift->break_minutes));
            $rate = (float) $member->hourly_rate;

            return [
                'member_id' => $member->id,
                'employee_code' => $member->employee_code,
                'full_name' => $member->full_name,
                'job_title' => $member->job_title,
                'status' => $member->status,
                'pay_currency_code' => $member->pay_currency_code,
                'hourly_rate' => number_format($rate, 2, '.', ''),
                'attendance_days' => $records->filter(fn ($row) => in_array($row->status, ['present', 'late'], true))->count(),
                'late_days' => $records->where('status', 'late')->count(),
                'incomplete_checkouts' => $records->filter(fn ($row) => $row->check_in_at && !$row->check_out_at)->count(),
                'scheduled_shifts' => $memberShifts->count(),
                'planned_hours' => round($plannedMinutes / 60, 2),
                'worked_hours' => round($workedMinutes / 60, 2),
                'estimated_gross_pay' => number_format(($workedMinutes / 60) * $rate, 2, '.', ''),
            ];
        })->values();

        $totals = $rows->groupBy('pay_currency_code')->map(fn ($group, $currency): array => [
            'currency_code' => $currency,
            'estimated_gross_pay' => number_format((float) $group->sum(fn (array $row): float => (float) $row['estimated_gross_pay']), 2, '.', ''),
            'worked_hours' => round((float) $group->sum('worked_hours'), 2),
        ])->values();

        return response()->json([
            'period' => ['start_date' => $startDate, 'end_date' => $endDate],
            'members' => $rows,
            'totals_by_currency' => $totals,
            'summary' => [
                'employees' => $members->count(),
                'attendance_days' => (int) $rows->sum('attendance_days'),
                'late_days' => (int) $rows->sum('late_days'),
                'incomplete_checkouts' => (int) $rows->sum('incomplete_checkouts'),
                'worked_hours' => round((float) $rows->sum('worked_hours'), 2),
            ],
            'notice' => 'Draft estimate only. Confirm attendance, overtime, statutory deductions, allowances and local payroll rules before payment.',
        ]);
    }

    public function recordWorkforceAttendance(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'workforce_member_id' => ['required', 'integer', Rule::exists('factory_workforce_members', 'id')->where('business_id', $business->id)],
            'attendance_date' => ['nullable', 'date', 'before_or_equal:today'],
            'action' => ['required', Rule::in(['check_in', 'check_out'])],
            'status' => ['sometimes', Rule::in(['present', 'late'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $attendance = DB::transaction(function () use ($request, $business, $data) {
            $member = \App\Models\FactoryWorkforceMember::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($data['workforce_member_id']);
            abort_unless($member->status === 'active', 422, 'Only active employees can record attendance.');
            $date = $data['attendance_date'] ?? today()->toDateString();
            $row = \App\Models\FactoryWorkforceAttendance::query()->where('workforce_member_id', $member->id)->whereDate('attendance_date', $date)->lockForUpdate()->first();
            if ($data['action'] === 'check_in') {
                abort_if($row?->check_in_at, 422, 'Attendance check-in has already been recorded for this date.');
                abort_if($row?->check_out_at, 422, 'Attendance is already closed for this date.');
                $row ??= new \App\Models\FactoryWorkforceAttendance(['business_id' => $business->id, 'workforce_member_id' => $member->id, 'attendance_date' => $date]);
                $row->fill(['check_in_at' => now(), 'status' => $data['status'] ?? 'present', 'notes' => $data['notes'] ?? null, 'recorded_by' => $request->user()->id])->save();
            } else {
                abort_unless($row && $row->check_in_at, 422, 'Check-in must be recorded before check-out.');
                abort_if($row->check_out_at, 422, 'Attendance check-out has already been recorded.');
                $row->update(['check_out_at' => now(), 'notes' => $data['notes'] ?? $row->notes]);
            }
            return $row->fresh(['member:id,employee_code,full_name,job_title']);
        });
        return response()->json($attendance, $data['action'] === 'check_in' ? 201 : 200);
    }

    public function storeWorkforceLeave(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'workforce_member_id' => ['required', 'integer', Rule::exists('factory_workforce_members', 'id')->where('business_id', $business->id)],
            'leave_type' => ['required', Rule::in(['annual', 'sick', 'unpaid', 'emergency', 'other'])],
            'starts_on' => ['required', 'date', 'after_or_equal:today'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $leave = DB::transaction(function () use ($business, $data) {
            $member = \App\Models\FactoryWorkforceMember::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($data['workforce_member_id']);
            abort_unless($member->status === 'active', 422, 'Leave can only be requested for an active employee.');
            $conflict = \App\Models\FactoryWorkforceLeaveRequest::query()->where('workforce_member_id', $member->id)
                ->whereIn('status', ['pending', 'approved'])->whereDate('starts_on', '<=', $data['ends_on'])->whereDate('ends_on', '>=', $data['starts_on'])->exists();
            abort_if($conflict, 422, 'This employee already has a pending or approved leave request for overlapping dates.');
            return \App\Models\FactoryWorkforceLeaveRequest::query()->create([...$data, 'business_id' => $business->id, 'status' => 'pending'])->load('member:id,employee_code,full_name');
        }, attempts: 3);
        return response()->json($leave, 201);
    }

    public function reviewWorkforceLeave(Request $request, Business $business, \App\Models\FactoryWorkforceLeaveRequest $leaveRequest): JsonResponse
    {
        abort_unless((int) $leaveRequest->business_id === (int) $business->id, 404);
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected'])], 'review_notes' => ['nullable', 'string', 'max:2000']]);
        $leave = DB::transaction(function () use ($request, $business, $leaveRequest, $data) {
            $leave = \App\Models\FactoryWorkforceLeaveRequest::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($leaveRequest->id);
            abort_unless($leave->status === 'pending', 422, 'Only pending leave requests can be reviewed.');
            if ($data['status'] === 'approved') {
                $start = \Illuminate\Support\Carbon::parse($leave->starts_on)->startOfDay();
                $end = \Illuminate\Support\Carbon::parse($leave->ends_on)->addDay()->startOfDay();
                $conflict = \App\Models\FactoryWorkforceShift::query()->where('workforce_member_id', $leave->workforce_member_id)
                    ->where('status', 'scheduled')->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
                abort_if($conflict, 422, 'The requested leave overlaps a scheduled shift. Reschedule the shift before approving leave.');
            }
            $leave->update(['status' => $data['status'], 'review_notes' => $data['review_notes'] ?? null, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            return $leave->fresh(['member:id,employee_code,full_name']);
        });
        return response()->json($leave);
    }

    public function machines(Business $business): JsonResponse
    {
        $machines = \App\Models\FactoryProductionMachine::query()
            ->where('business_id', $business->id)
            ->with(['assignments' => fn ($query) => $query
                ->where('scheduled_end_at', '>=', now())
                ->with('workOrder:id,work_order_number,product_id,status')
                ->orderBy('scheduled_start_at')])
            ->orderBy('name')->get();

        return response()->json(['machines' => $machines]);
    }

    public function storeMachine(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'machine_code' => ['required', 'string', 'max:64', Rule::unique('factory_production_machines', 'machine_code')->where('business_id', $business->id)],
            'name' => ['required', 'string', 'max:180'],
            'machine_type' => ['nullable', 'string', 'max:100'],
            'capacity_per_hour' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'capacity_unit' => ['required', 'string', 'max:24'],
            'available_hours_per_day' => ['required', 'numeric', 'gt:0', 'lte:24'],
            'status' => ['sometimes', Rule::in(['active', 'maintenance', 'inactive'])],
            'last_maintenance_at' => ['nullable', 'date'],
            'next_maintenance_at' => ['nullable', 'date', 'after_or_equal:last_maintenance_at'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $machine = \App\Models\FactoryProductionMachine::query()->create([
            ...$data,
            'business_id' => $business->id,
            'status' => $data['status'] ?? 'active',
        ]);

        return response()->json($machine, 201);
    }

    public function assignMachine(Request $request, Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'machine_id' => ['required', 'integer', Rule::exists('factory_production_machines', 'id')->where('business_id', $business->id)],
            'scheduled_start_at' => ['required', 'date'],
            'scheduled_end_at' => ['required', 'date', 'after:scheduled_start_at'],
            'planned_hours' => ['required', 'numeric', 'gt:0', 'max:720'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $assignment = DB::transaction(function () use ($request, $business, $workOrder, $data) {
            $order = ProductionWorkOrder::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($workOrder->id);
            abort_if(in_array($order->status, ['completed', 'cancelled'], true), 422, 'A completed or cancelled work order cannot be scheduled.');
            $machine = \App\Models\FactoryProductionMachine::query()
                ->where('business_id', $business->id)->lockForUpdate()->findOrFail($data['machine_id']);
            abort_unless($machine->status === 'active', 422, 'Only active machines can be scheduled.');
            $maintenanceDate = $machine->next_maintenance_at?->toDateString();
            $scheduleStartDate = \Illuminate\Support\Carbon::parse($data['scheduled_start_at'])->toDateString();
            $scheduleEndDate = \Illuminate\Support\Carbon::parse($data['scheduled_end_at'])->toDateString();
            abort_if(
                $maintenanceDate && $maintenanceDate >= $scheduleStartDate && $maintenanceDate <= $scheduleEndDate,
                422,
                'The schedule overlaps the machine maintenance date.'
            );
            $overlap = \App\Models\ProductionWorkOrderMachineAssignment::query()
                ->where('machine_id', $machine->id)
                ->where('scheduled_start_at', '<', $data['scheduled_end_at'])
                ->where('scheduled_end_at', '>', $data['scheduled_start_at'])
                ->exists();
            abort_if($overlap, 422, 'This machine already has an overlapping production booking.');

            return \App\Models\ProductionWorkOrderMachineAssignment::query()->create([
                ...$data,
                'business_id' => $business->id,
                'work_order_id' => $order->id,
                'assigned_by' => $request->user()->id,
            ])->load('machine:id,machine_code,name,capacity_per_hour,capacity_unit');
        }, attempts: 3);

        return response()->json($assignment, 201);
    }

    public function workOrderCosts(Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $costs = $workOrder->costs()->orderByDesc('incurred_at')->orderByDesc('id')->get();
        $totals = $costs->groupBy('currency_code')->map(fn ($rows, string $currency): array => [
            'currency_code' => $currency,
            'total' => number_format((float) $rows->sum('amount'), 2, '.', ''),
        ])->sortBy('currency_code')->values();

        return response()->json(['costs' => $costs, 'totals_by_currency' => $totals]);
    }

    public function storeWorkOrderCost(Request $request, Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'cost_category' => ['required', Rule::in(['materials', 'labor', 'electricity', 'machine', 'overhead', 'other'])],
            'description' => ['required', 'string', 'max:180'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'currency_code' => ['required', 'string', 'size:3', 'alpha'],
            'incurred_at' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $cost = DB::transaction(function () use ($request, $business, $workOrder, $data) {
            $locked = ProductionWorkOrder::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($workOrder->id);
            abort_if($locked->status === 'cancelled', 422, 'Costs cannot be added to a cancelled work order.');
            return $locked->costs()->create([
                ...$data,
                'business_id' => $business->id,
                'currency_code' => strtoupper($data['currency_code']),
                'incurred_at' => $data['incurred_at'] ?? now(),
                'recorded_by' => $request->user()->id,
            ]);
        });

        return response()->json($cost, 201);
    }

    public function productionBatches(Request $request, Business $business): JsonResponse
    {
        $query = \App\Models\FactoryProductionBatch::query()->where('business_id', $business->id)
            ->when($request->filled('status'), fn ($builder) => $builder->where('status', $request->query('status')))
            ->when($request->filled('search'), fn ($builder) => $builder->where('batch_code', 'like', '%'.$request->query('search').'%'));

        $batches = (clone $query)->with([
            'workOrder:id,work_order_number,product_id,status,quality_status',
            'workOrder.product:id,name,sku',
            'certificate',
        ])->latest('manufactured_at')->latest('id')
            ->paginate(min(max((int) $request->query('per_page', 30), 1), 100));

        return response()->json([
            'batches' => $batches,
            'summary' => [
                'total' => (clone $query)->count(),
                'released' => (clone $query)->where('status', 'released')->count(),
                'quarantined' => (clone $query)->where('status', 'quarantined')->count(),
                'units' => (int) (clone $query)->sum('quantity'),
            ],
        ]);
    }

    public function storeProductionBatch(Request $request, Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'batch_code' => ['required', 'string', 'max:80', Rule::unique('factory_production_batches', 'batch_code')->where('business_id', $business->id)],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'manufactured_at' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $batch = DB::transaction(function () use ($request, $business, $workOrder, $data) {
            $order = ProductionWorkOrder::query()->where('business_id', $business->id)
                ->with(['materials.material', 'qualityInspections.defects'])
                ->lockForUpdate()->findOrFail($workOrder->id);
            abort_unless($order->status === 'completed' && $order->quality_status === 'passed', 422, 'Only completed work orders with passed quality status can be certified.');
            $alreadyBatched = (int) \App\Models\FactoryProductionBatch::query()
                ->where('business_id', $business->id)->where('work_order_id', $order->id)->sum('quantity');
            abort_if($alreadyBatched + $data['quantity'] > (int) $order->completed_quantity, 422, 'Batch quantity exceeds the remaining completed production quantity.');
            $openDefects = $order->qualityInspections->flatMap->defects->where('disposition', 'open')->count();
            abort_if($openDefects > 0, 422, 'Resolve all open quality defects before creating a certified batch.');

            $materialTraceability = $order->materials->map(fn ($line): array => [
                'material_id' => $line->production_material_id,
                'material_code' => $line->material?->material_code,
                'material_name' => $line->material?->name,
                'required_quantity' => (int) $line->required_quantity,
                'issued_quantity' => (int) $line->issued_quantity,
                'unit' => $line->material?->unit,
            ])->values()->all();

            $batch = \App\Models\FactoryProductionBatch::query()->create([
                'business_id' => $business->id,
                'work_order_id' => $order->id,
                'batch_code' => $data['batch_code'],
                'quantity' => $data['quantity'],
                'manufactured_at' => $data['manufactured_at'],
                'status' => 'released',
                'material_traceability' => $materialTraceability,
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            $inspectionSummary = $order->qualityInspections->map(fn ($inspection): array => [
                'inspection_id' => $inspection->id,
                'stage' => $inspection->inspection_stage,
                'result' => $inspection->result,
                'sample_quantity' => (int) $inspection->sample_quantity,
                'inspected_at' => $inspection->inspected_at?->toDateString(),
                'defects_recorded' => $inspection->defects->count(),
                'resolved_defects' => $inspection->defects->whereIn('disposition', ['reworked', 'accepted', 'scrapped'])->count(),
            ])->values()->all();

            $certificate = \App\Models\FactoryQualityCertificate::query()->create([
                'business_id' => $business->id,
                'batch_id' => $batch->id,
                'certificate_number' => 'QC-'.$business->id.'-'.$batch->id.'-'.strtoupper(substr(sha1($data['batch_code']), 0, 6)),
                'issued_by' => $request->user()->id,
                'issued_at' => today()->toDateString(),
                'inspection_result' => 'passed',
                'inspection_summary' => $inspectionSummary,
                'notes' => 'Generated from the completed work order quality record.',
            ]);

            return $batch->load(['workOrder:id,work_order_number,product_id,status,quality_status', 'workOrder.product:id,name,sku', 'certificate']);
        });

        return response()->json([
            'batch' => $batch,
            'traceability_url' => url('/factory/quality?batch='.urlencode($batch->batch_code)),
        ], 201);
    }

    public function productionBatchByCode(Request $request, Business $business, string $batchCode): JsonResponse
    {
        $batch = \App\Models\FactoryProductionBatch::query()
            ->where('business_id', $business->id)->where('batch_code', $batchCode)
            ->with(['workOrder:id,work_order_number,product_id,status,quality_status', 'workOrder.product:id,name,sku', 'certificate.issuer:id,name'])
            ->firstOrFail();

        return response()->json([
            'batch' => $batch,
            'traceability_url' => url('/factory/batches/'.rawurlencode($batch->batch_code)),
        ]);
    }

    public function productionBatch(Request $request, Business $business, \App\Models\FactoryProductionBatch $batch): JsonResponse
    {
        abort_unless((int) $batch->business_id === (int) $business->id, 404);
        return response()->json([
            'batch' => $batch->load(['workOrder:id,work_order_number,product_id,status,quality_status', 'workOrder.product:id,name,sku', 'certificate.issuer:id,name']),
            'traceability_url' => url('/factory/quality?batch='.urlencode($batch->batch_code)),
        ]);
    }

    public function qualityInspections(Request $request, Business $business): JsonResponse
    {
        $query = \App\Models\FactoryQualityInspection::query()->where('business_id', $business->id)
            ->with(['workOrder:id,work_order_number,product_id,status,quality_status', 'workOrder.product:id,name,sku', 'inspector:id,name', 'defects']);
        if ($request->filled('result')) {
            $query->where('result', $request->query('result'));
        }
        $inspections = $query->latest('inspected_at')->latest('id')
            ->paginate(min(max((int) $request->query('per_page', 30), 1), 100));
        $defects = \App\Models\FactoryQualityDefect::query()->where('business_id', $business->id);
        return response()->json([
            'inspections' => $inspections,
            'summary' => [
                'inspections' => (clone $query)->count(),
                'passed' => (clone $query)->where('result', 'passed')->count(),
                'failed' => (clone $query)->where('result', 'failed')->count(),
                'rework' => (clone $query)->where('result', 'rework')->count(),
                'open_defects' => (clone $defects)->where('disposition', 'open')->count(),
                'resolved_defects' => (clone $defects)->whereIn('disposition', ['reworked', 'accepted', 'scrapped'])->count(),
            ],
        ]);
    }

    public function storeQualityInspection(Request $request, Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'inspected_at' => ['nullable', 'date', 'before_or_equal:today'],
            'inspection_stage' => ['required', 'string', 'max:80'],
            'result' => ['required', Rule::in(['passed', 'failed', 'rework'])],
            'sample_quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $inspection = DB::transaction(function () use ($request, $business, $workOrder, $data) {
            $order = ProductionWorkOrder::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($workOrder->id);
            abort_unless($order->status === 'quality_check', 422, 'Inspections can only be recorded while the work order is in quality check.');
            $inspection = \App\Models\FactoryQualityInspection::query()->create([
                'business_id' => $business->id,
                'work_order_id' => $order->id,
                'inspector_id' => $request->user()->id,
                'inspected_at' => $data['inspected_at'] ?? today()->toDateString(),
                'inspection_stage' => $data['inspection_stage'],
                'result' => $data['result'],
                'sample_quantity' => $data['sample_quantity'],
                'notes' => $data['notes'] ?? null,
            ]);
            $order->update([
                'quality_status' => $data['result'],
                'quality_notes' => $data['notes'] ?? $order->quality_notes,
                'updated_by' => $request->user()->id,
            ]);
            return $inspection->load(['workOrder:id,work_order_number,status,quality_status', 'inspector:id,name', 'defects']);
        });
        return response()->json($inspection, 201);
    }

    public function storeQualityDefect(Request $request, Business $business, \App\Models\FactoryQualityInspection $inspection): JsonResponse
    {
        abort_unless((int) $inspection->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'defect_code' => ['required', 'string', 'max:64'],
            'severity' => ['required', Rule::in(['minor', 'major', 'critical'])],
            'description' => ['required', 'string', 'min:3', 'max:3000'],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ]);
        $defect = DB::transaction(function () use ($business, $inspection, $data) {
            $locked = \App\Models\FactoryQualityInspection::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($inspection->id);
            abort_unless($locked->result !== 'passed', 422, 'Defects cannot be added to an inspection that passed.');
            $defect = \App\Models\FactoryQualityDefect::query()->create([
                'business_id' => $business->id,
                'inspection_id' => $locked->id,
                ...$data,
            ]);
            return $defect->fresh();
        });
        return response()->json($defect, 201);
    }

    public function resolveQualityDefect(Request $request, Business $business, \App\Models\FactoryQualityDefect $defect): JsonResponse
    {
        abort_unless((int) $defect->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'disposition' => ['required', Rule::in(['reworked', 'accepted', 'scrapped'])],
            'resolution_notes' => ['required', 'string', 'min:3', 'max:3000'],
        ]);
        $resolved = DB::transaction(function () use ($request, $business, $defect, $data) {
            $locked = \App\Models\FactoryQualityDefect::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($defect->id);
            abort_unless($locked->disposition === 'open', 422, 'This defect has already been resolved.');
            $locked->update([
                'disposition' => $data['disposition'],
                'resolution_notes' => $data['resolution_notes'],
                'resolved_by' => $request->user()->id,
                'resolved_at' => now(),
            ]);
            return $locked->fresh(['inspection:id,work_order_id,inspection_stage,result', 'resolver:id,name']);
        });
        return response()->json($resolved);
    }

    public function reviewQuality(Request $request, Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'quality_status' => ['required', Rule::in(['passed', 'failed', 'rework'])],
            'quality_notes' => ['required', 'string', 'min:3', 'max:5000'],
        ]);
        $order = DB::transaction(function () use ($request, $business, $workOrder, $data): ProductionWorkOrder {
            $locked = ProductionWorkOrder::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($workOrder->id);
            abort_unless($locked->status === 'quality_check', 422, 'Quality review is only available while the work order is in quality check.');
            $locked->update([
                'quality_status' => $data['quality_status'],
                'quality_notes' => $data['quality_notes'],
                'updated_by' => $request->user()->id,
            ]);
            return $locked->fresh(['product:id,name,sku', 'materials.material:id,material_code,name,unit']);
        });
        return response()->json($order);
    }


    public function receiveFinishedGoods(Request $request, Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $result = DB::transaction(function () use ($request, $business, $workOrder, $data): array {
            $order = ProductionWorkOrder::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($workOrder->id);
            abort_unless($order->status === 'completed' && $order->quality_status === 'passed', 422, 'Only completed, quality-approved work orders can be received into a warehouse.');
            $warehouse = Warehouse::query()->where('business_id', $business->id)->where('is_active', true)->lockForUpdate()->findOrFail($data['warehouse_id']);
            abort_if(WarehouseStockAudit::query()->where('warehouse_id', $warehouse->id)->where('status', 'in_progress')->exists(), 422, 'Warehouse receipts are paused while a stock audit is in progress.');

            $quantity = (int) $data['quantity'];
            $remaining = (int) $order->completed_quantity - (int) $order->warehouse_received_quantity;
            abort_if($quantity > $remaining, 422, 'Receipt quantity exceeds the unreceived completed production quantity.');

            $product = Product::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($order->product_id);
            $stock = WarehouseStock::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'product_id' => $product->id],
                ['quantity' => 0]
            );
            $stock = WarehouseStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
            $before = (int) $stock->quantity;
            $after = $before + $quantity;
            $productBefore = (int) $product->stock_quantity;
            abort_if($after > 4294967295 || $productBefore + $quantity > 4294967295, 422, 'Finished goods stock exceeds the supported quantity limit.');

            $newReceived = (int) $order->warehouse_received_quantity + $quantity;
            $batchNumber = 'PROD-'.$order->id.'-'.$newReceived;
            WarehouseStockBatch::query()->create([
                'business_id' => $business->id,
                'warehouse_id' => $warehouse->id,
                'product_id' => $product->id,
                'batch_number' => $batchNumber,
                'quantity_received' => $quantity,
                'quantity_remaining' => $quantity,
                'received_at' => now(),
            ]);
            $stock->update(['quantity' => $after]);
            $product->update(['stock_quantity' => $productBefore + $quantity]);
            $order->update(['warehouse_received_quantity' => $newReceived, 'updated_by' => $request->user()->id]);
            $movement = WarehouseMovement::query()->create([
                'business_id' => $business->id,
                'warehouse_id' => $warehouse->id,
                'product_id' => $product->id,
                'user_id' => $request->user()->id,
                'movement_type' => 'production_receipt',
                'quantity_change' => $quantity,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'reference' => $order->work_order_number,
                'notes' => trim('Finished goods received from production work order. '.$batchNumber.' '.($data['notes'] ?? '')),
            ]);

            return [
                'work_order' => $order->fresh(['product:id,name,sku']),
                'warehouse' => $warehouse,
                'warehouse_stock' => $stock->fresh()->load('product:id,name,sku,stock_quantity'),
                'product' => $product->fresh(),
                'batch' => WarehouseStockBatch::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->where('batch_number', $batchNumber)->first(),
                'movement' => $movement,
                'remaining_to_receive' => (int) $order->completed_quantity - $newReceived,
            ];
        }, attempts: 3);

        return response()->json($result, 201);
    }

    public function updateStatus(Request $request, Business $business, ProductionWorkOrder $workOrder): JsonResponse
    {
        abort_unless((int) $workOrder->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['planned', 'in_progress', 'quality_check', 'completed', 'cancelled'])],
            'completed_quantity' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
            'quality_status' => ['sometimes', Rule::in(['not_inspected', 'passed', 'failed', 'rework'])],
            'quality_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $order = DB::transaction(function () use ($request, $workOrder, $data): ProductionWorkOrder {
            $locked = ProductionWorkOrder::query()->lockForUpdate()->findOrFail($workOrder->id);
            $allowed = [
                'draft' => ['planned', 'cancelled'],
                'planned' => ['cancelled'],
                'in_progress' => ['quality_check', 'cancelled'],
                'quality_check' => ['in_progress', 'completed', 'cancelled'],
                'completed' => [],
                'cancelled' => [],
            ];
            abort_unless(in_array($data['status'], $allowed[$locked->status] ?? [], true), 422, 'Invalid production status transition.');
            $completed = (int) ($data['completed_quantity'] ?? $locked->completed_quantity);
            abort_if($completed > (int) $locked->planned_quantity, 422, 'Completed quantity cannot exceed planned quantity.');
            if ($data['status'] === 'completed') {
                abort_unless($locked->quality_status === 'passed', 422, 'An authorized quality review must pass before completing a work order.');
                abort_unless($completed > 0, 422, 'Record a positive completed quantity before completing a work order.');
            }
            $locked->fill([
                'status' => $data['status'],
                'completed_quantity' => $completed,
                'quality_status' => $data['quality_status'] ?? $locked->quality_status,
                'quality_notes' => $data['quality_notes'] ?? $locked->quality_notes,
                'updated_by' => $request->user()->id,
                'started_at' => $data['status'] === 'in_progress' ? ($locked->started_at ?? now()) : $locked->started_at,
                'completed_at' => $data['status'] === 'completed' ? now() : $locked->completed_at,
            ])->save();

            return $locked->fresh(['product:id,name,sku', 'materials.material:id,material_code,name,unit']);
        });

        return response()->json($order);
    }
}

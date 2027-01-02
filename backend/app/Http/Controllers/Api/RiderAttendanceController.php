<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderAttendance;
use App\Models\RiderLeaveRequest;
use App\Models\RiderShift;
use App\Models\RiderShiftTemplate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RiderAttendanceController extends Controller
{
    public function riderDashboard(Request $request): JsonResponse
    {
        $riderId = $request->user()->id;

        return response()->json([
            'upcoming_shifts' => RiderShift::query()->where('rider_id', $riderId)
                ->where('status', 'scheduled')->where(function ($query): void {
                    $query->where('ends_at', '>=', now())->orWhereHas('attendance', fn ($attendance) => $attendance->whereNotNull('checked_in_at')->whereNull('checked_out_at'));
                })
                ->with('attendance:id,shift_id,checked_in_at,checked_out_at,status,late_minutes,worked_minutes')
                ->orderBy('starts_at')->limit(20)->get(),
            'attendance' => RiderAttendance::query()->where('rider_id', $riderId)
                ->with('shift:id,title,starts_at,ends_at,timezone')->latest('checked_in_at')->paginate(20),
            'leave_requests' => RiderLeaveRequest::query()->where('rider_id', $riderId)
                ->latest('starts_on')->paginate(20),
            'active_check_in' => RiderAttendance::query()->where('rider_id', $riderId)
                ->whereNotNull('checked_in_at')->whereNull('checked_out_at')
                ->with('shift:id,title,starts_at,ends_at')->first(),
        ]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        $data = $request->validate(['shift_id' => ['required', 'integer', 'exists:rider_shifts,id'], 'rider_note' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $riderId = $request->user()->id;

        $attendance = DB::transaction(function () use ($data, $riderId) {
            $shift = RiderShift::query()->whereKey($data['shift_id'])->where('rider_id', $riderId)->lockForUpdate()->firstOrFail();
            if ($shift->status !== 'scheduled') {
                throw ValidationException::withMessages(['shift_id' => ['This shift is not available for check-in.']]);
            }
            if (now()->lt($shift->starts_at) || now()->gt($shift->ends_at)) {
                throw ValidationException::withMessages(['shift_id' => ['Check-in is available only during the assigned shift window.']]);
            }
            if (RiderAttendance::query()->where('shift_id', $shift->id)->exists()) {
                throw ValidationException::withMessages(['shift_id' => ['Attendance has already been recorded for this shift.']]);
            }
            $lateMinutes = max(0, (int) $shift->starts_at->copy()->addMinutes($shift->grace_minutes)->diffInMinutes(now(), false));
            return RiderAttendance::query()->create([
                'rider_id' => $riderId, 'shift_id' => $shift->id, 'checked_in_at' => now(),
                'status' => $lateMinutes > 0 ? 'late' : 'present', 'late_minutes' => $lateMinutes,
                'rider_note' => $data['rider_note'] ?? null,
            ]);
        });

        return response()->json(['message' => 'Check-in recorded using the server timestamp.', 'attendance' => $attendance->load('shift:id,title,starts_at,ends_at')], 201);
    }

    public function checkOut(Request $request, RiderAttendance $attendance): JsonResponse
    {
        abort_unless($attendance->rider_id === $request->user()->id, 404);
        $attendance = DB::transaction(function () use ($attendance) {
            $record = RiderAttendance::query()->whereKey($attendance->id)->lockForUpdate()->firstOrFail();
            if (! $record->checked_in_at || $record->checked_out_at) {
                throw ValidationException::withMessages(['attendance' => ['A valid active check-in is required before check-out.']]);
            }
            if (now()->lt($record->checked_in_at)) {
                throw ValidationException::withMessages(['attendance' => ['Check-out time cannot precede check-in.']]);
            }
            $record->checked_out_at = now();
            if ($record->shift && now()->lt($record->shift->ends_at)) {
                $record->exception_code = 'early_check_out';
                $record->exception_note = 'Rider checked out before the assigned shift end.';
            }
            $record->worked_minutes = (int) $record->checked_in_at->diffInMinutes($record->checked_out_at);
            $record->save();
            return $record;
        });

        return response()->json(['message' => 'Check-out recorded.', 'attendance' => $attendance->load('shift:id,title,starts_at,ends_at')]);
    }

    public function requestLeave(Request $request): JsonResponse
    {
        $data = $request->validate([
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $riderId = $request->user()->id;
        $overlap = RiderLeaveRequest::query()->where('rider_id', $riderId)->whereIn('status', ['pending', 'approved'])
            ->whereDate('starts_on', '<=', $data['ends_on'])->whereDate('ends_on', '>=', $data['starts_on'])->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['starts_on' => ['A pending or approved leave request already overlaps these dates.']]);
        }
        $conflict = RiderShift::query()->where('rider_id', $riderId)->where('status', 'scheduled')
            ->whereDate('starts_at', '<=', $data['ends_on'])->whereDate('ends_at', '>=', $data['starts_on'])->exists();
        if ($conflict) {
            throw ValidationException::withMessages(['starts_on' => ['You have scheduled shifts during these dates. Contact operations before requesting leave.']]);
        }

        $leave = RiderLeaveRequest::query()->create($data + ['rider_id' => $riderId]);
        return response()->json(['message' => 'Leave request submitted for review.', 'leave_request' => $leave], 201);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $query = RiderShift::query()->with(['rider:id,name,email', 'attendance']);
        if ($request->filled('from')) $query->whereDate('starts_at', '>=', $request->date('from'));
        if ($request->filled('to')) $query->whereDate('starts_at', '<=', $request->date('to'));
        if ($request->filled('rider_id')) $query->where('rider_id', $request->integer('rider_id'));
        if ($request->filled('status')) $query->where('status', $request->string('status'));
        return response()->json(['shifts' => $query->orderBy('starts_at')->paginate(50), 'riders' => User::query()
            ->whereHas('roles', fn ($q) => $q->where('code', 'rider'))
            ->whereHas('riderProfile', fn ($q) => $q->where('approval_status', 'approved'))
            ->orderBy('name')->get(['id', 'name', 'email'])]);
    }

    public function createShift(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rider_id' => ['required', 'integer', 'exists:users,id'],
            'title' => ['required', 'string', 'max:120'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'timezone' => ['sometimes', 'string', 'timezone'],
            'grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:180'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $rider = User::query()->findOrFail($data['rider_id']);
        if (! $rider->hasRole('rider') || $rider->riderProfile?->approval_status !== 'approved') {
            throw ValidationException::withMessages(['rider_id' => ['Select an approved rider account.']]);
        }
        $startsAt = CarbonImmutable::parse($data['starts_at']);
        $endsAt = CarbonImmutable::parse($data['ends_at']);
        $overlap = RiderShift::query()->where('rider_id', $rider->id)->where('status', 'scheduled')
            ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)->exists();
        if ($overlap) throw ValidationException::withMessages(['starts_at' => ['This rider already has an overlapping scheduled shift.']]);

        $data['starts_at'] = $startsAt;
        $data['ends_at'] = $endsAt;
        $data['status'] = 'scheduled';
        $shift = RiderShift::query()->create($data + ['created_by' => $request->user()->id]);
        return response()->json(['message' => 'Rider shift scheduled.', 'shift' => $shift->load('rider:id,name,email')], 201);
    }

    public function cancelShift(RiderShift $shift): JsonResponse
    {
        if ($shift->attendance()->exists()) {
            throw ValidationException::withMessages(['shift' => ['A shift with attendance records cannot be cancelled.']]);
        }
        $shift->update(['status' => 'cancelled']);
        return response()->json(['message' => 'Shift cancelled.', 'shift' => $shift->fresh()]);
    }

    public function shiftTemplates(): JsonResponse
    {
        return response()->json(['templates' => RiderShiftTemplate::query()
            ->with('rider:id,name,email')->orderBy('is_active', 'desc')->orderBy('weekday')
            ->paginate(50)]);
    }

    public function createShiftTemplate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rider_id' => ['required', 'integer', 'exists:users,id'],
            'title' => ['required', 'string', 'max:120'],
            'weekday' => ['required', 'integer', 'between:0,6'],
            'starts_at_local' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:960'],
            'timezone' => ['required', 'timezone'],
            'grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:180'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $rider = User::query()->findOrFail($data['rider_id']);
        if (! $rider->hasRole('rider') || $rider->riderProfile?->approval_status !== 'approved') {
            throw ValidationException::withMessages(['rider_id' => ['Select an approved rider account.']]);
        }
        $template = RiderShiftTemplate::query()->create($data + [
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);
        return response()->json(['message' => 'Recurring shift template created.', 'template' => $template->load('rider:id,name,email')], 201);
    }

    public function updateShiftTemplate(Request $request, RiderShiftTemplate $template): JsonResponse
    {
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'effective_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $template->update($data);
        return response()->json(['message' => 'Recurring shift template updated.', 'template' => $template->fresh()->load('rider:id,name,email')]);
    }

    public function attendanceExceptions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'exception_code' => ['sometimes', Rule::in(['missed_check_in', 'early_check_out'])],
            'rider_id' => ['sometimes', 'integer', 'exists:users,id'],
        ]);
        $query = RiderAttendance::query()->whereNotNull('exception_code')
            ->with(['rider:id,name,email', 'shift:id,title,starts_at,ends_at,timezone']);
        if (! empty($data['from'])) $query->whereDate('created_at', '>=', $data['from']);
        if (! empty($data['to'])) $query->whereDate('created_at', '<=', $data['to']);
        if (! empty($data['exception_code'])) $query->where('exception_code', $data['exception_code']);
        if (! empty($data['rider_id'])) $query->where('rider_id', $data['rider_id']);
        return response()->json(['exceptions' => $query->latest()->paginate(100)]);
    }

    public function payrollSummary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $records = RiderAttendance::query()->whereNotNull('checked_in_at')->whereNotNull('checked_out_at')
            ->whereNotNull('worked_minutes')
            ->whereHas('shift', fn ($query) => $query->where('status', 'scheduled'))
            ->whereDate('checked_in_at', '>=', $data['from'])
            ->whereDate('checked_in_at', '<=', $data['to'])
            ->with('rider:id,name,email')->get();

        $rows = $records->groupBy('rider_id')->map(function ($items): array {
            $rider = $items->first()->rider;
            return [
                'rider_id' => $rider->id,
                'rider_name' => $rider->name,
                'email' => $rider->email,
                'verified_shifts' => $items->count(),
                'worked_minutes' => (int) $items->sum('worked_minutes'),
                'late_minutes' => (int) $items->sum('late_minutes'),
                'early_check_outs' => $items->where('exception_code', 'early_check_out')->count(),
            ];
        })->values();

        return response()->json([
            'period' => $data,
            'basis' => 'Only completed check-in/check-out records are included. Amounts are not calculated because no approved hourly pay rate is configured.',
            'totals' => [
                'riders' => $rows->count(),
                'verified_shifts' => $records->count(),
                'worked_minutes' => (int) $records->sum('worked_minutes'),
                'worked_hours' => round($records->sum('worked_minutes') / 60, 2),
            ],
            'rows' => $rows,
        ]);
    }

    public function exportPayrollSummary(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $records = RiderAttendance::query()->whereNotNull('checked_in_at')->whereNotNull('checked_out_at')
            ->whereNotNull('worked_minutes')
            ->whereHas('shift', fn ($query) => $query->where('status', 'scheduled'))
            ->whereDate('checked_in_at', '>=', $data['from'])
            ->whereDate('checked_in_at', '<=', $data['to'])
            ->with('rider:id,name,email')->get();
        $rows = $records->groupBy('rider_id')->map(fn ($items) => [
            $items->first()->rider->id,
            $items->first()->rider->name,
            $items->first()->rider->email,
            $items->count(),
            (int) $items->sum('worked_minutes'),
            round($items->sum('worked_minutes') / 60, 2),
            (int) $items->sum('late_minutes'),
            $items->where('exception_code', 'early_check_out')->count(),
        ])->values()->all();

        return response()->streamDownload(function () use ($rows): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['rider_id', 'rider_name', 'email', 'verified_shifts', 'worked_minutes', 'worked_hours', 'late_minutes', 'early_check_outs']);
            foreach ($rows as $row) fputcsv($stream, $row);
            fclose($stream);
        }, 'chacha-rider-payroll-attendance-'.$data['from'].'-to-'.$data['to'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function leaveRequests(Request $request): JsonResponse
    {
        $query = RiderLeaveRequest::query()->with('rider:id,name,email')->latest('starts_on');
        if ($request->filled('status')) $query->where('status', $request->string('status'));
        return response()->json(['leave_requests' => $query->paginate(50)]);
    }

    public function reviewLeave(Request $request, RiderLeaveRequest $leave): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected'])], 'review_note' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        if ($leave->status !== 'pending') throw ValidationException::withMessages(['status' => ['Only pending leave requests can be reviewed.']]);
        if ($data['status'] === 'approved') {
            $conflict = RiderShift::query()->where('rider_id', $leave->rider_id)->where('status', 'scheduled')
                ->whereDate('starts_at', '<=', $leave->ends_on)->whereDate('ends_at', '>=', $leave->starts_on)->exists();
            if ($conflict) throw ValidationException::withMessages(['status' => ['Resolve the rider\'s scheduled shifts before approving this leave.']]);
        }
        $leave->update(['status' => $data['status'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null]);
        return response()->json(['message' => 'Leave request reviewed.', 'leave_request' => $leave->fresh()->load('rider:id,name,email')]);
    }

    public function attendanceReport(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['sometimes', 'date'], 'to' => ['sometimes', 'date', 'after_or_equal:from'], 'rider_id' => ['sometimes', 'integer', 'exists:users,id'], 'status' => ['sometimes', Rule::in(['present', 'late'])]]);
        $query = RiderAttendance::query()->with(['rider:id,name,email', 'shift:id,title,starts_at,ends_at,timezone']);
        if (! empty($data['from'])) $query->whereDate('checked_in_at', '>=', $data['from']);
        if (! empty($data['to'])) $query->whereDate('checked_in_at', '<=', $data['to']);
        if (! empty($data['rider_id'])) $query->where('rider_id', $data['rider_id']);
        if (! empty($data['status'])) $query->where('status', $data['status']);
        return response()->json(['attendance' => $query->latest('checked_in_at')->paginate(100)]);
    }
}

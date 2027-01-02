<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderVehicle;
use App\Models\RiderVehicleFuelLog;
use App\Models\RiderVehicleMaintenance;
use App\Models\OperatingExpense;
use App\Models\OperatingExpenseEvent;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RiderFleetController extends Controller
{
    public function riderIndex(Request $request): JsonResponse
    {
        $vehicles = RiderVehicle::query()->where('rider_id', $request->user()->id)
            ->with(['maintenanceRecords' => fn ($q) => $q->latest()->limit(10), 'fuelLogs' => fn ($q) => $q->latest('filled_on')->limit(20)])
            ->latest()->get();
        return response()->json([
            'vehicles' => $vehicles,
            'summary' => [
                'assigned' => $vehicles->where('status', 'assigned')->count(),
                'in_maintenance' => $vehicles->where('status', 'maintenance')->count(),
                'service_due' => $vehicles->filter(fn ($v) => $v->next_service_due_on && $v->next_service_due_on->isPast())->count(),
                'maintenance_pending' => RiderVehicleMaintenance::query()->where('rider_id', $request->user()->id)->where('status', 'submitted')->count(),
                'fuel_logs_pending' => RiderVehicleFuelLog::query()->where('rider_id', $request->user()->id)->where('status', 'submitted')->count(),
            ],
        ]);
    }

    public function adminIndex(): JsonResponse
    {
        return response()->json([
            'vehicles' => RiderVehicle::query()->with('rider:id,name,email')->latest()->paginate(50),
            'riders' => User::query()->whereHas('roles', fn ($q) => $q->where('code', 'rider'))
                ->whereHas('riderProfile', fn ($q) => $q->where('approval_status', 'approved'))
                ->orderBy('name')->get(['id', 'name', 'email']),
            'maintenance' => RiderVehicleMaintenance::query()->with(['vehicle:id,registration_number','rider:id,name'])->latest()->paginate(50, ['*'], 'maintenance_page'),
            'fuel_logs' => RiderVehicleFuelLog::query()->with(['vehicle:id,registration_number','rider:id,name'])->latest('filled_on')->paginate(50, ['*'], 'fuel_page'),
            'summary' => [
                'vehicles_total' => RiderVehicle::query()->count(),
                'vehicles_assigned' => RiderVehicle::query()->whereNotNull('rider_id')->where('status', 'assigned')->count(),
                'vehicles_in_maintenance' => RiderVehicle::query()->where('status', 'maintenance')->count(),
                'maintenance_pending' => RiderVehicleMaintenance::query()->where('status', 'submitted')->count(),
                'fuel_logs_pending' => RiderVehicleFuelLog::query()->where('status', 'submitted')->count(),
            ],
        ]);
    }

    public function storeVehicle(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rider_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'vehicle_type' => ['required', Rule::in(['motorcycle','scooter','car','van','bicycle','other'])],
            'make' => ['nullable','string','max:100'],
            'model' => ['nullable','string','max:100'],
            'registration_number' => ['required','string','max:80','unique:rider_vehicles,registration_number'],
            'ownership_type' => ['required', Rule::in(['rider_owned','chacha_owned','leased'])],
            'model_year' => ['nullable','integer','between:1950,2100'],
            'odometer_km' => ['nullable','integer','min:0','max:999999999'],
            'status' => ['required', Rule::in(['available','assigned','maintenance','retired'])],
            'next_service_due_on' => ['nullable','date'],
            'next_service_odometer_km' => ['nullable','integer','min:0'],
            'notes' => ['nullable','string','max:3000'],
        ]);
        if (!empty($data['rider_id'])) {
            $rider = User::query()->findOrFail($data['rider_id']);
            abort_unless($rider->hasRole('rider') && $rider->riderProfile?->approval_status === 'approved', 422, 'Vehicle can only be assigned to an approved rider.');
            $data['status'] = 'assigned';
        } elseif ($data['status'] === 'assigned') {
            abort(422, 'An assigned vehicle must have an approved rider.');
        }
        $vehicle = RiderVehicle::query()->create($data + ['created_by' => $request->user()->id]);
        return response()->json(['vehicle' => $vehicle->load('rider:id,name,email')], 201);
    }

    public function updateVehicle(Request $request, RiderVehicle $vehicle): JsonResponse
    {
        $data = $request->validate([
            'rider_id' => ['sometimes','nullable','integer',Rule::exists('users','id')],
            'status' => ['sometimes', Rule::in(['available','assigned','maintenance','retired'])],
            'next_service_due_on' => ['sometimes','nullable','date'],
            'next_service_odometer_km' => ['sometimes','nullable','integer','min:0'],
            'odometer_km' => ['sometimes','integer','min:0','gte:'.$vehicle->odometer_km],
            'notes' => ['sometimes','nullable','string','max:3000'],
        ]);
        if (array_key_exists('rider_id', $data) && $data['rider_id']) {
            $rider = User::query()->findOrFail($data['rider_id']);
            abort_unless($rider->hasRole('rider') && $rider->riderProfile?->approval_status === 'approved', 422, 'Vehicle can only be assigned to an approved rider.');
            $data['status'] = 'assigned';
        } elseif (array_key_exists('rider_id', $data) && !$data['rider_id']) {
            $data['status'] = 'available';
        }
        abort_if(($data['status'] ?? $vehicle->status) === 'assigned' && !array_key_exists('rider_id', $data) && !$vehicle->rider_id, 422, 'Assign an approved rider before setting status to assigned.');
        $vehicle->update($data);
        return response()->json(['vehicle' => $vehicle->fresh()->load('rider:id,name,email')]);
    }

    public function submitMaintenance(Request $request, RiderVehicle $vehicle): JsonResponse
    {
        abort_unless((int) $vehicle->rider_id === (int) $request->user()->id && !in_array($vehicle->status, ['retired'], true), 404);
        $data = $request->validate([
            'maintenance_type' => ['required', Rule::in(['routine_service','repair','tyres','brakes','electrical','accident_damage','other'])],
            'description' => ['required','string','max:3000'],
            'service_date' => ['nullable','date','before_or_equal:today'],
            'odometer_km' => ['nullable','integer','min:0','gte:'.$vehicle->odometer_km],
            'cost_minor' => ['nullable','integer','min:0','max:999999999999'],
            'currency' => ['nullable','required_with:cost_minor','string','size:3'],
        ]);
        $record = RiderVehicleMaintenance::query()->create($data + ['vehicle_id'=>$vehicle->id,'rider_id'=>$request->user()->id,'status'=>'submitted']);
        if (isset($data['odometer_km'])) $vehicle->update(['odometer_km'=>$data['odometer_km']]);
        return response()->json(['maintenance'=>$record,'message'=>'Maintenance record submitted for operations review.'],201);
    }

    public function submitFuelLog(Request $request, RiderVehicle $vehicle): JsonResponse
    {
        abort_unless((int) $vehicle->rider_id === (int) $request->user()->id && !in_array($vehicle->status, ['retired'], true), 404);
        $data = $request->validate([
            'filled_on' => ['required','date_format:Y-m-d','before_or_equal:today'],
            'odometer_km' => ['required','integer','min:0','gte:'.$vehicle->odometer_km],
            'quantity_litres' => ['required','numeric','gt:0','max:99999.999'],
            'amount_minor' => ['required','integer','min:0','max:999999999999'],
            'currency' => ['required','string','size:3'],
            'station' => ['nullable','string','max:160'],
            'receipt_reference' => ['nullable','string','max:500'],
        ]);
        $log = RiderVehicleFuelLog::query()->create($data + ['vehicle_id'=>$vehicle->id,'rider_id'=>$request->user()->id,'status'=>'submitted']);
        $vehicle->update(['odometer_km'=>$data['odometer_km']]);
        return response()->json(['fuel_log'=>$log,'message'=>'Fuel log submitted for review.'],201);
    }

    public function reviewMaintenance(Request $request, RiderVehicleMaintenance $maintenance): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved','rejected','completed'])],
            'admin_note' => ['nullable','string','max:2000'],
        ]);
        abort_if($maintenance->status !== 'submitted', 409, 'Only submitted maintenance records can be reviewed.');
        $maintenance->update($data + ['reviewed_by'=>$request->user()->id,'reviewed_at'=>now()]);
        if ($data['status'] === 'completed') {
            $maintenance->vehicle()->update(['status'=>'assigned']);
        } elseif ($data['status'] === 'approved') {
            $maintenance->vehicle()->update(['status'=>'maintenance']);
        }
        return response()->json(['maintenance'=>$maintenance->fresh()->load(['vehicle','rider:id,name'])]);
    }


    public function createOperatingExpenseFromMaintenance(Request $request, RiderVehicleMaintenance $maintenance): JsonResponse
    {
        abort_unless(in_array($maintenance->status, ['approved', 'completed'], true), 409, 'Maintenance must be approved before expense submission.');
        abort_unless($maintenance->cost_minor !== null && $maintenance->cost_minor > 0 && $maintenance->currency, 422, 'A positive maintenance cost and currency are required.');
        $expense = DB::transaction(function () use ($maintenance, $request): OperatingExpense {
            $existing = OperatingExpense::query()->where('source_type', 'rider_maintenance')->where('source_id', $maintenance->id)->first();
            if ($existing) return $existing;
            $expense = OperatingExpense::query()->create([
                'category' => 'logistics',
                'description' => 'Rider vehicle maintenance: '.$maintenance->maintenance_type.' — '.$maintenance->description,
                'vendor_name' => $maintenance->vehicle?->registration_number,
                'amount_minor' => $maintenance->cost_minor,
                'currency_code' => strtoupper($maintenance->currency),
                'reference' => 'RIDER-MAINT-'.$maintenance->id,
                'source_type' => 'rider_maintenance',
                'source_id' => $maintenance->id,
                'status' => 'pending_review',
                'expense_date' => $maintenance->service_date ?? $maintenance->created_at->toDateString(),
                'evidence_note' => 'Generated from rider maintenance record #'.$maintenance->id.'. '.$maintenance->admin_note,
                'created_by' => $request->user()->id,
            ]);
            OperatingExpenseEvent::query()->create([
                'expense_id' => $expense->id, 'event_type' => 'submitted', 'to_status' => 'pending_review',
                'note' => 'Imported from rider fleet maintenance record #'.$maintenance->id,
                'actor_id' => $request->user()->id,
            ]);
            return $expense;
        });
        return response()->json(['message' => 'Maintenance cost added to operating expenses for independent finance approval.', 'expense' => $expense], 201);
    }

    public function createOperatingExpenseFromFuel(Request $request, RiderVehicleFuelLog $fuelLog): JsonResponse
    {
        abort_unless($fuelLog->status === 'approved', 409, 'Fuel log must be approved before expense submission.');
        abort_unless($fuelLog->amount_minor > 0, 422, 'Fuel amount must be positive.');
        $expense = DB::transaction(function () use ($fuelLog, $request): OperatingExpense {
            $existing = OperatingExpense::query()->where('source_type', 'rider_fuel')->where('source_id', $fuelLog->id)->first();
            if ($existing) return $existing;
            $expense = OperatingExpense::query()->create([
                'category' => 'logistics',
                'description' => 'Rider vehicle fuel: '.$fuelLog->quantity_litres.' litres',
                'vendor_name' => $fuelLog->station ?: $fuelLog->vehicle?->registration_number,
                'amount_minor' => $fuelLog->amount_minor,
                'currency_code' => strtoupper($fuelLog->currency),
                'reference' => 'RIDER-FUEL-'.$fuelLog->id,
                'source_type' => 'rider_fuel',
                'source_id' => $fuelLog->id,
                'status' => 'pending_review',
                'expense_date' => $fuelLog->filled_on,
                'evidence_note' => 'Generated from approved rider fuel log #'.$fuelLog->id.'. Receipt reference: '.($fuelLog->receipt_reference ?: 'not supplied'),
                'created_by' => $request->user()->id,
            ]);
            OperatingExpenseEvent::query()->create([
                'expense_id' => $expense->id, 'event_type' => 'submitted', 'to_status' => 'pending_review',
                'note' => 'Imported from rider fuel log #'.$fuelLog->id,
                'actor_id' => $request->user()->id,
            ]);
            return $expense;
        });
        return response()->json(['message' => 'Fuel cost added to operating expenses for independent finance approval.', 'expense' => $expense], 201);
    }

    public function reviewFuelLog(Request $request, RiderVehicleFuelLog $fuelLog): JsonResponse
    {
        $data = $request->validate(['status'=>['required',Rule::in(['approved','rejected'])]]);
        abort_if($fuelLog->status !== 'submitted', 409, 'Only submitted fuel logs can be reviewed.');
        $fuelLog->update(['status'=>$data['status']]);
        return response()->json(['fuel_log'=>$fuelLog->fresh()]);
    }
}

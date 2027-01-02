<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderProfile;
use App\Models\RiderSafetyIncident;
use App\Models\RiderShift;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RiderSafetyController extends Controller
{
    public function riderIndex(Request $request): JsonResponse
    {
        $riderId = $request->user()->id;

        return response()->json([
            'open_incidents' => RiderSafetyIncident::query()->where('rider_id', $riderId)
                ->whereIn('status', ['open', 'acknowledged'])->latest('reported_at')->get(),
            'history' => RiderSafetyIncident::query()->where('rider_id', $riderId)
                ->latest('reported_at')->limit(30)->get(),
            'active_shift' => RiderShift::query()->where('rider_id', $riderId)->where('status', 'scheduled')
                ->where('starts_at', '<=', now())->where('ends_at', '>=', now())
                ->with('attendance:id,shift_id,checked_in_at,checked_out_at')->first(),
        ]);
    }

    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'incident_type' => ['required', Rule::in(['emergency_sos', 'accident', 'vehicle_breakdown', 'security_threat', 'medical_assistance', 'other'])],
            'severity' => ['sometimes', Rule::in(['urgent', 'critical'])],
            'description' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $profile = RiderProfile::query()->where('user_id', $request->user()->id)->first();
        if (! $profile || $profile->approval_status !== 'approved') {
            throw ValidationException::withMessages(['rider' => ['Only approved riders can submit safety incidents.']]);
        }

        $incident = DB::transaction(function () use ($data, $request, $profile) {
            $profile->update(['availability_status' => 'busy']);
            return RiderSafetyIncident::query()->create([
                'rider_id' => $request->user()->id,
                'incident_type' => $data['incident_type'],
                'severity' => $data['severity'] ?? ($data['incident_type'] === 'emergency_sos' ? 'critical' : 'urgent'),
                'description' => $data['description'] ?? null,
                'latitude' => $data['latitude'] ?? ($profile->location_sharing_enabled ? $profile->latitude : null),
                'longitude' => $data['longitude'] ?? ($profile->location_sharing_enabled ? $profile->longitude : null),
                'reported_at' => now(),
                'status' => 'open',
            ]);
        });

        return response()->json(['message' => 'Safety alert sent to CHACHA operations.', 'incident' => $incident], 201);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'acknowledged', 'resolved'])],
            'severity' => ['sometimes', Rule::in(['urgent', 'critical'])],
        ]);

        $incidents = RiderSafetyIncident::query()->with('rider:id,name,email')
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['severity'] ?? null, fn ($q, $severity) => $q->where('severity', $severity))
            ->latest('reported_at')->paginate(50);

        $riders = RiderProfile::query()->with('user:id,name,email')
            ->where('approval_status', 'approved')
            ->where('location_sharing_enabled', true)
            ->whereNotNull('latitude')->whereNotNull('longitude')
            ->where('location_updated_at', '>=', now()->subMinutes(5))
            ->get()->map(fn (RiderProfile $profile) => [
                'rider_id' => $profile->user_id,
                'name' => $profile->user?->name,
                'availability_status' => $profile->availability_status,
                'latitude' => $profile->latitude,
                'longitude' => $profile->longitude,
                'location_updated_at' => $profile->location_updated_at,
            ]);

        return response()->json([
            'incidents' => $incidents,
            'live_duty' => [
                'fresh_location_riders' => $riders,
                'open_incidents' => RiderSafetyIncident::query()->whereIn('status', ['open', 'acknowledged'])->count(),
                'critical_incidents' => RiderSafetyIncident::query()->where('status', '!=', 'resolved')->where('severity', 'critical')->count(),
            ],
        ]);
    }

    public function acknowledge(Request $request, RiderSafetyIncident $incident): JsonResponse
    {
        if ($incident->status !== 'open') {
            throw ValidationException::withMessages(['incident' => ['Only open incidents can be acknowledged.']]);
        }

        $incident->update([
            'status' => 'acknowledged',
            'acknowledged_by' => $request->user()->id,
            'acknowledged_at' => now(),
        ]);

        return response()->json(['message' => 'Incident acknowledged.', 'incident' => $incident->fresh()->load('rider:id,name,email')]);
    }

    public function resolve(Request $request, RiderSafetyIncident $incident): JsonResponse
    {
        $data = $request->validate(['resolution_note' => ['required', 'string', 'max:2000']]);
        if ($incident->status === 'resolved') {
            throw ValidationException::withMessages(['incident' => ['This incident is already resolved.']]);
        }

        $incident->update([
            'status' => 'resolved',
            'resolved_by' => $request->user()->id,
            'resolved_at' => now(),
            'resolution_note' => $data['resolution_note'],
        ]);

        return response()->json(['message' => 'Incident marked resolved.', 'incident' => $incident->fresh()->load('rider:id,name,email')]);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RiderManagementController extends Controller
{
    public function index(): JsonResponse
    {
        $riders = User::query()
            ->whereHas('roles', fn ($query) => $query->where('code', 'rider'))
            ->with('riderProfile.cities:id,name,country_id')
            ->orderBy('name')
            ->paginate(30);

        return response()->json($riders);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'max:128'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'vehicle_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'vehicle_registration' => ['sometimes', 'nullable', 'string', 'max:80'],
            'city_ids' => ['sometimes', 'array'],
            'city_ids.*' => ['integer', 'distinct', Rule::exists('cities', 'id')->where('is_active', true)],
        ]);

        $rider = DB::transaction(function () use ($data): User {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);

            $role = Role::query()->where('code', 'rider')->firstOrFail();
            $role->users()->attach($user->id);

            $profile = $user->riderProfile()->create([
                'phone' => $data['phone'] ?? null,
                'vehicle_type' => $data['vehicle_type'] ?? null,
                'vehicle_registration' => $data['vehicle_registration'] ?? null,
                'approval_status' => 'pending',
                'availability_status' => 'offline',
            ]);
            $profile->cities()->sync($data['city_ids'] ?? []);

            return $user;
        });

        return response()->json([
            'message' => 'Rider account created and awaiting approval.',
            'rider' => $rider->load('riderProfile.cities:id,name,country_id'),
        ], 201);
    }

    public function updateApproval(Request $request, User $rider): JsonResponse
    {
        abort_unless($rider->hasRole('rider'), 404);

        $data = $request->validate([
            'approval_status' => ['required', Rule::in(['approved', 'rejected', 'suspended'])],
        ]);

        $profile = $rider->riderProfile;
        if (! $profile) {
            throw ValidationException::withMessages([
                'rider' => ['Rider profile is missing.'],
            ]);
        }

        $profile->update([
            'approval_status' => $data['approval_status'],
            'availability_status' => $data['approval_status'] === 'approved' ? $profile->availability_status : 'offline',
            'approved_by' => $data['approval_status'] === 'approved' ? $request->user()->id : null,
            'approved_at' => $data['approval_status'] === 'approved' ? now() : null,
        ]);

        return response()->json(['rider' => $rider->fresh()->load('riderProfile.cities:id,name,country_id')]);
    }

    public function updateCoverage(Request $request, User $rider): JsonResponse
    {
        abort_unless($rider->hasRole('rider'), 404);

        $data = $request->validate([
            'city_ids' => ['required', 'array', 'max:100'],
            'city_ids.*' => ['required', 'integer', 'distinct', Rule::exists('cities', 'id')->where('is_active', true)],
        ]);

        $profile = $rider->riderProfile;
        if (! $profile) {
            throw ValidationException::withMessages(['rider' => ['Rider profile is missing.']]);
        }

        $profile->cities()->sync($data['city_ids']);

        return response()->json([
            'rider' => $rider->fresh()->load('riderProfile.cities:id,name,country_id'),
        ]);
    }

    public function myProfile(Request $request): JsonResponse
    {
        $profile = $request->user()->riderProfile;
        if (! $profile) {
            throw ValidationException::withMessages([
                'rider' => ['Rider profile has not been created. Contact operations.'],
            ]);
        }

        return response()->json(['rider_profile' => $profile]);
    }

    public function updateLocation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $profile = $request->user()->riderProfile;
        if (! $profile || $profile->approval_status !== 'approved') {
            throw ValidationException::withMessages([
                'location' => ['Only approved riders can share live location.'],
            ]);
        }

        $profile->update([
            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],
            'location_updated_at' => now(),
            'location_sharing_enabled' => true,
        ]);

        return response()->json(['rider_profile' => $profile->fresh()]);
    }

    public function stopLocation(Request $request): JsonResponse
    {
        $profile = $request->user()->riderProfile;
        if ($profile) {
            $profile->update([
                'latitude' => null,
                'longitude' => null,
                'location_updated_at' => null,
                'location_sharing_enabled' => false,
            ]);
        }

        return response()->json(['message' => 'Live location sharing stopped.']);
    }

    public function updateAvailability(Request $request): JsonResponse
    {
        $data = $request->validate([
            'availability_status' => ['required', Rule::in(['available', 'offline'])],
        ]);

        $profile = $request->user()->riderProfile;
        if (! $profile || $profile->approval_status !== 'approved') {
            throw ValidationException::withMessages([
                'availability_status' => ['Only approved riders can change availability.'],
            ]);
        }

        if ($data['availability_status'] === 'offline' && $request->user()->deliveryAssignments()
            ->whereIn('status', ['assigned', 'picked_up', 'in_transit'])->exists()) {
            throw ValidationException::withMessages([
                'availability_status' => ['Complete or resolve active deliveries before going offline.'],
            ]);
        }

        $profile->update(['availability_status' => $data['availability_status']]);

        return response()->json(['rider_profile' => $profile->fresh()]);
    }
}

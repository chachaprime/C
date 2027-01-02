<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\City;
use App\Models\FranchiseApplication;
use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class FranchiseApplicationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'proposed_name' => ['required', 'string', 'max:180'],
            'legal_name' => ['required', 'string', 'max:180'],
            'registration_number' => ['nullable', 'string', 'max:100'],
            'country_id' => ['required', 'integer', Rule::exists('countries', 'id')->where('is_active', true)],
            'city_id' => ['required', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
            'contact_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:180'],
            'phone' => ['required', 'string', 'max:40'],
            'address' => ['required', 'string', 'max:500'],
            'business_plan' => ['nullable', 'string', 'max:5000'],
        ]);
        abort_unless(City::query()->whereKey($data['city_id'])->where('country_id', $data['country_id'])->where('is_active', true)->exists(), 422, 'Selected city does not belong to the selected country.');
        abort_if(FranchiseApplication::query()->where('user_id', $request->user()->id)->where('status', 'pending_review')->exists(), 409, 'You already have a franchise application awaiting review.');

        $application = DB::transaction(function () use ($request, $data): FranchiseApplication {
            $application = FranchiseApplication::query()->create([
                ...$data,
                'user_id' => $request->user()->id,
                'status' => 'pending_review',
            ]);
            $applicantRole = Role::query()->where('code', 'franchise_applicant')->firstOrFail();
            DB::table('user_roles')->insertOrIgnore([
                'user_id' => $request->user()->id,
                'role_id' => $applicantRole->id,
                'assigned_at' => now(),
            ]);
            return $application;
        });

        return response()->json(['application' => $application, 'message' => 'Franchise application submitted for central review. No franchise business or branch has been activated yet.'], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        return response()->json(['applications' => FranchiseApplication::query()->where('user_id', $request->user()->id)
            ->with(['country:id,name,code', 'city:id,name', 'business:id,name,slug,status'])
            ->latest()->paginate(20)]);
    }

    public function adminIndex(): JsonResponse
    {
        return response()->json(['applications' => FranchiseApplication::query()
            ->with(['applicant:id,name,email', 'country:id,name,code', 'city:id,name', 'reviewer:id,name', 'business:id,name,status'])
            ->latest()->paginate(30)]);
    }

    public function review(Request $request, FranchiseApplication $application): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'review_note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $application = DB::transaction(function () use ($request, $application, $data): FranchiseApplication {
            $locked = FranchiseApplication::query()->lockForUpdate()->findOrFail($application->id);
            abort_unless($locked->status === 'pending_review', 409, 'Only pending franchise applications can be reviewed.');
            $business = null;

            if ($data['decision'] === 'approved') {
                $franchiseRole = Role::query()->where('code', 'franchise')->firstOrFail();
                $business = Business::query()->create([
                    'name' => $locked->proposed_name,
                    'slug' => Str::slug($locked->proposed_name).'-'.Str::lower(Str::random(7)),
                    'business_type' => 'franchise',
                    'status' => 'active',
                    'created_by' => $locked->user_id,
                    'settings' => ['franchise_application_id' => $locked->id],
                ]);
                DB::table('business_members')->insert([
                    'business_id' => $business->id,
                    'user_id' => $locked->user_id,
                    'role_id' => $franchiseRole->id,
                    'status' => 'active',
                    'joined_at' => now(),
                ]);
                DB::table('user_roles')->insertOrIgnore([
                    'user_id' => $locked->user_id,
                    'role_id' => $franchiseRole->id,
                    'assigned_at' => now(),
                ]);
                $applicantRoleId = Role::query()->where('code', 'franchise_applicant')->value('id');
                if ($applicantRoleId) {
                    DB::table('user_roles')->where('user_id', $locked->user_id)
                        ->where('role_id', $applicantRoleId)->delete();
                }
            }

            $locked->update([
                'status' => $data['decision'],
                'business_id' => $business?->id,
                'review_note' => $data['review_note'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            return $locked->fresh(['applicant:id,name,email', 'business:id,name,slug,status', 'reviewer:id,name']);
        });

        return response()->json(['application' => $application]);
    }
}

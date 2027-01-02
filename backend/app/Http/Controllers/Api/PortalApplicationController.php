<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\PortalApplication;
use App\Models\PortalApplicationDocument;
use App\Models\Role;
use App\Notifications\PortalApplicationStatusNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortalApplicationController extends Controller
{
    private const PORTAL_ROLES = [
        'supplier', 'factory', 'distributor', 'rider',
        'affiliate', 'influencer', 'pickup_point_manager', 'franchise_applicant',
        'warehouse_manager', 'b2b_buyer',
    ];

    private const DOCUMENT_TYPES = [
        'business_license', 'government_id', 'address_proof',
        'driving_license', 'vehicle_registration', 'social_profile',
        'tax_certificate', 'bank_proof', 'company_profile', 'other',
    ];

    private function requiredDocuments(string $role): array
    {
        return match ($role) {
            'rider' => ['government_id', 'driving_license', 'vehicle_registration'],
            'affiliate', 'influencer' => ['government_id', 'social_profile'],
            'pickup_point_manager', 'warehouse_manager' => ['government_id', 'address_proof'],
            'b2b_buyer' => ['government_id', 'business_license'],
            default => ['government_id', 'business_license', 'address_proof'],
        };
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'portal_role' => ['required', 'string', Rule::in(self::PORTAL_ROLES)],
            'legal_name' => ['required', 'string', 'max:180'],
            'business_name' => ['nullable', 'string', 'max:180'],
            'registration_number' => ['nullable', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:40'],
            'country_id' => ['required', 'integer', Rule::exists('countries', 'id')->where('is_active', true)],
            'city_id' => ['required', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
            'address' => ['required', 'string', 'max:500'],
            'profile_data' => ['nullable', 'array'],
            'profile_data.website' => ['nullable', 'url', 'max:255'],
            'profile_data.social_url' => ['nullable', 'url', 'max:255'],
            'profile_data.vehicle_type' => ['nullable', 'string', 'max:80'],
            'profile_data.portal_details' => ['nullable', 'array'],
            'profile_data.portal_details.*' => ['nullable', 'string', 'max:1000'],
        ]);

        abort_unless(
            \App\Models\City::query()
                ->whereKey($data['city_id'])
                ->where('country_id', $data['country_id'])
                ->where('is_active', true)
                ->exists(),
            422,
            'Selected city does not belong to the selected country.'
        );

        $existing = PortalApplication::query()
            ->where('user_id', $request->user()->id)
            ->where('portal_role', $data['portal_role'])
            ->whereIn('status', ['documents_pending', 'pending_review', 'needs_information', 'approved'])
            ->exists();

        abort_if($existing, 409, 'An application for this portal already exists or is awaiting review.');

        $application = PortalApplication::query()->create([
            ...$data,
            'user_id' => $request->user()->id,
            'status' => 'documents_pending',
        ]);

        return response()->json([
            'message' => 'Application profile saved. Upload the required documents and submit it for review.',
            'application' => $application->load(['country:id,name,code', 'city:id,name']),
            'required_documents' => $this->requiredDocuments($application->portal_role),
        ], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        $applications = PortalApplication::query()
            ->where('user_id', $request->user()->id)
            ->with([
                'country:id,name,code',
                'city:id,name',
                'documents:id,portal_application_id,document_type,original_name,status,review_note,created_at',
            ])
            ->latest()
            ->get()
            ->map(function (PortalApplication $application): PortalApplication {
                $latestDocuments = $application->documents
                    ->sortByDesc('id')
                    ->unique('document_type')
                    ->values();
                $application->setRelation('documents', $latestDocuments);
                $application->setAttribute('required_documents', $this->requiredDocuments($application->portal_role));
                return $application;
            });

        return response()->json(['applications' => $applications]);
    }

    public function uploadDocument(Request $request, PortalApplication $application): JsonResponse
    {
        abort_unless($application->user_id === $request->user()->id, 404);
        abort_if(in_array($application->status, ['pending_review', 'approved'], true), 409, 'Documents cannot be changed while the application is under review or approved.');
        abort_unless($request->user()->email_verified_at !== null, 403, 'Verify your email address before uploading identity documents.');

        $data = $request->validate([
            'document_type' => ['required', 'string', Rule::in(self::DOCUMENT_TYPES)],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $file = $request->file('file');
        $path = $file->store('portal-applications/'.$application->id, 'local');

        $document = $application->documents()->create([
            'document_type' => $data['document_type'],
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'file_path' => $path,
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'file_size' => $file->getSize(),
            'status' => 'pending_review',
        ]);

        return response()->json([
            'message' => 'Document uploaded to private storage.',
            'document' => $document->makeHidden('file_path'),
        ], 201);
    }

    public function submit(Request $request, PortalApplication $application): JsonResponse
    {
        abort_unless($application->user_id === $request->user()->id, 404);
        abort_unless($request->user()->email_verified_at !== null, 403, 'Verify your email address before submitting an application.');
        abort_if(in_array($application->status, ['pending_review', 'approved'], true), 409, 'This application has already been submitted.');

        $latestDocuments = $application->documents()
            ->orderByDesc('id')
            ->get()
            ->unique('document_type')
            ->keyBy('document_type');

        $required = $this->requiredDocuments($application->portal_role);
        $missing = collect($required)->filter(
            fn (string $type) => ! $latestDocuments->has($type) || $latestDocuments[$type]->status === 'rejected'
        )->values()->all();

        if ($missing !== []) {
            return response()->json([
                'message' => 'Upload every required document before submitting your application.',
                'missing_documents' => $missing,
            ], 422);
        }

        $application->update([
            'status' => 'pending_review',
            'submitted_at' => now(),
        ]);

        return response()->json([
            'message' => 'Your application has been submitted for CHACHA review.',
            'application' => $application->fresh()->load('documents:id,portal_application_id,document_type,status'),
        ]);
    }

    public function adminIndex(): JsonResponse
    {
        return response()->json([
            'applications' => PortalApplication::query()
                ->with([
                    'applicant:id,name,email,email_verified_at',
                    'country:id,name,code',
                    'city:id,name',
                    'reviewer:id,name',
                    'documents:id,portal_application_id,document_type,original_name,mime_type,file_size,status,review_note,reviewed_at',
                ])
                ->latest()
                ->paginate(30)
                ->through(function (PortalApplication $application): PortalApplication {
                    $application->setAttribute('required_documents', $this->requiredDocuments($application->portal_role));
                    return $application;
                }),
        ]);
    }

    public function reviewDocument(Request $request, PortalApplicationDocument $document): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);

        abort_unless($document->application->status === 'pending_review', 409, 'Documents can only be reviewed after the applicant submits the application.');

        $document->update([
            'status' => $data['decision'],
            'review_note' => $data['review_note'] ?? null,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        if ($data['decision'] === 'rejected') {
            $application = $document->application;
            $message = 'A verification document was not accepted. Please read the reviewer note, upload a replacement and resubmit your application.';
            $application->update([
                'status' => 'needs_information',
                'review_note' => $message,
            ]);

            try {
                $application->applicant->notify(new PortalApplicationStatusNotification($application, $message));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return response()->json(['document' => $document->fresh()->makeHidden('file_path')]);
    }

    public function review(Request $request, PortalApplication $application): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected', 'needs_information'])],
            'review_note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        abort_unless($application->status === 'pending_review', 409, 'Only submitted applications can be reviewed.');

        if ($data['decision'] === 'approved') {
            $latestDocuments = $application->documents()->orderByDesc('id')->get()->unique('document_type')->keyBy('document_type');
            $unapproved = collect($this->requiredDocuments($application->portal_role))
                ->filter(fn (string $type) => ! $latestDocuments->has($type) || $latestDocuments[$type]->status !== 'approved')
                ->values()->all();

            abort_if($unapproved !== [], 422, 'Approve all required documents before approving this application.');
        }

        DB::transaction(function () use ($request, $application, $data): void {
            $locked = PortalApplication::query()->lockForUpdate()->findOrFail($application->id);

            if ($data['decision'] === 'approved') {
                $role = Role::query()->where('code', $locked->portal_role)->firstOrFail();

                if (in_array($locked->portal_role, ['supplier', 'factory', 'distributor'], true)) {
                    $businessName = $locked->business_name ?: $locked->legal_name;
                    $business = Business::query()->create([
                        'name' => $businessName,
                        'slug' => Str::slug($businessName).'-'.Str::lower(Str::random(7)),
                        'business_type' => $locked->portal_role,
                        'status' => 'active',
                        'created_by' => $locked->user_id,
                        'settings' => ['portal_application_id' => $locked->id],
                    ]);

                    DB::table('business_members')->insertOrIgnore([
                        'business_id' => $business->id,
                        'user_id' => $locked->user_id,
                        'role_id' => $role->id,
                        'status' => 'active',
                        'joined_at' => now(),
                    ]);
                }

                DB::table('user_roles')->insertOrIgnore([
                    'user_id' => $locked->user_id,
                    'role_id' => $role->id,
                    'assigned_at' => now(),
                ]);

                if ($locked->portal_role === 'rider') {
                    $rider = \App\Models\User::query()->findOrFail($locked->user_id);
                    $profile = $rider->riderProfile()->firstOrCreate([], [
                        'phone' => $locked->phone,
                        'vehicle_type' => $locked->profile_data['vehicle_type'] ?? null,
                        'approval_status' => 'pending',
                        'availability_status' => 'offline',
                    ]);
                    $profile->cities()->syncWithoutDetaching([$locked->city_id]);
                }

                if ($locked->portal_role === 'pickup_point_manager') {
                    $manager = \App\Models\User::query()->findOrFail($locked->user_id);
                    $pointCode = 'CP-APP-'.$locked->id;
                    DB::table('pickup_points')->insertOrIgnore([
                        'code' => $pointCode,
                        'name' => $locked->business_name ?: ($locked->legal_name.' Pickup Point'),
                        'provider_code' => 'chacha',
                        'country_id' => $locked->country_id,
                        'city_id' => $locked->city_id,
                        'address' => $locked->address,
                        'contact_phone' => $locked->phone,
                        'manager_user_id' => $manager->id,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $locked->update([
                'status' => $data['decision'],
                'review_note' => $data['review_note'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
        });

        $updated = $application->fresh()->load(['applicant:id,name,email', 'reviewer:id,name']);
        $message = match ($updated->status) {
            'approved' => 'Your CHACHA portal application has been approved. Your role access is now enabled.',
            'rejected' => 'Your CHACHA portal application was not approved. Please read the administrator review note.',
            default => 'CHACHA needs additional information before your portal application can be approved.',
        };

        try {
            $updated->applicant->notify(new PortalApplicationStatusNotification($updated, $message));
        } catch (\Throwable $exception) {
            report($exception);
        }

        return response()->json(['application' => $updated]);
    }

    public function downloadDocument(Request $request, PortalApplicationDocument $document): StreamedResponse
    {
        $isOwner = $document->application->user_id === $request->user()->id;
        $isAdmin = $request->user()->hasRole('super_admin');
        abort_unless($isOwner || $isAdmin, 404);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->download($document->file_path, $document->original_name);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderAccidentClaim;
use App\Models\RiderDocument;
use App\Models\RiderInsurancePolicy;
use App\Models\RiderSafetyCourse;
use App\Models\RiderTrainingRecord;
use App\Models\RiderVehicleInspection;
use App\Models\RiderSafetyIncident;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RiderComplianceController extends Controller
{
    public function riderDashboard(Request $request): JsonResponse
    {
        $id = $request->user()->id;
        return response()->json([
            'insurance_policies' => RiderInsurancePolicy::query()->where('rider_id', $id)->latest()->get(),
            'documents' => RiderDocument::query()->where('rider_id', $id)->latest()->get(),
            'compliance_alerts' => [
                'expired_insurance' => RiderInsurancePolicy::query()->where('rider_id', $id)->where('status', 'expired')->count(),
                'expired_documents' => RiderDocument::query()->where('rider_id', $id)->whereDate('expires_on', '<', today())->count(),
                'documents_expiring_30_days' => RiderDocument::query()->where('rider_id', $id)->whereNotNull('expires_on')->whereBetween('expires_on', [today(), today()->addDays(30)])->count(),
                'insurance_expiring_30_days' => RiderInsurancePolicy::query()->where('rider_id', $id)->where('status', 'verified')->whereBetween('expires_on', [today(), today()->addDays(30)])->count(),
                'pending_training' => RiderTrainingRecord::query()->where('rider_id', $id)->where('status', 'pending')->count(),
                'overdue_inspections' => RiderVehicleInspection::query()->where('rider_id', $id)->whereNotNull('next_due_on')->whereDate('next_due_on', '<', today())->count(),
            ],
            'accident_claims' => RiderAccidentClaim::query()->where('rider_id', $id)->with('incident:id,incident_type,reported_at')->latest()->get(),
            'courses' => RiderSafetyCourse::query()->where('is_active', true)->orderBy('title')->get(),
            'training_records' => RiderTrainingRecord::query()->where('rider_id', $id)->with('course:id,title,validity_days')->latest()->get(),
            'vehicle_inspections' => RiderVehicleInspection::query()->where('rider_id', $id)->latest('inspected_on')->limit(30)->get(),
        ]);
    }

    public function submitInsurance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'insurer' => ['required', 'string', 'max:160'],
            'policy_number' => ['required', 'string', 'max:120'],
            'coverage_description' => ['nullable', 'string', 'max:3000'],
            'document_reference' => ['nullable', 'string', 'max:500'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'expires_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);
        $policy = RiderInsurancePolicy::query()->create($data + ['rider_id' => $request->user()->id, 'status' => 'pending']);
        return response()->json(['message' => 'Insurance policy submitted for verification.', 'policy' => $policy], 201);
    }


    public function submitDocument(Request $request): JsonResponse
    {
        $data = $request->validate([
            'document_type' => ['required', Rule::in(['driving_license', 'vehicle_registration', 'identity_document', 'work_permit', 'other'])],
            'document_number' => ['required', 'string', 'max:120'],
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('issued_on'), ['after_or_equal:issued_on'])],
            'issuing_authority' => ['nullable', 'string', 'max:160'],
            'document_reference' => ['nullable', 'string', 'max:500'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $file = $request->file('file');
        $path = $file->store('rider-compliance/'.$request->user()->id, 'local');
        try {
            $document = RiderDocument::query()->create(collect($data)->except('file')->all() + [
                'rider_id' => $request->user()->id,
                'file_path' => $path,
                'original_filename' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'file_size' => $file->getSize(),
                'status' => 'pending',
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
        return response()->json(['message' => 'Rider document uploaded to private storage for verification.', 'document' => $document], 201);
    }

    public function downloadDocument(Request $request, RiderDocument $document)
    {
        $isAdmin = $request->user()->hasRole('super_admin');
        abort_unless($isAdmin || (int) $document->rider_id === (int) $request->user()->id, 403);
        abort_unless($document->file_path && Storage::disk('local')->exists($document->file_path), 404);
        return Storage::disk('local')->download($document->file_path, $document->original_filename ?: 'rider-document');
    }

    public function reviewDocument(Request $request, RiderDocument $document): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected'])],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $document->update($data + ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        return response()->json(['document' => $document->fresh()->load('rider:id,name,email')]);
    }

    public function submitClaim(Request $request): JsonResponse
    {
        $data = $request->validate([
            'incident_id' => ['nullable', 'integer', Rule::exists('rider_safety_incidents', 'id')->where('rider_id', $request->user()->id)],
            'claim_type' => ['required', Rule::in(['injury', 'vehicle_damage', 'third_party_damage', 'theft', 'other'])],
            'incident_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'description' => ['required', 'string', 'max:5000'],
            'claimed_amount_minor' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'currency' => ['nullable', 'required_with:claimed_amount_minor', 'string', 'size:3'],
        ]);
        $claim = RiderAccidentClaim::query()->create($data + ['rider_id' => $request->user()->id, 'status' => 'submitted']);
        return response()->json(['message' => 'Accident claim submitted for review; no payment is implied.', 'claim' => $claim], 201);
    }

    public function submitTraining(Request $request): JsonResponse
    {
        $data = $request->validate([
            'course_id' => ['required', 'integer', Rule::exists('rider_safety_courses', 'id')->where('is_active', true)],
            'completed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'evidence_reference' => ['nullable', 'string', 'max:500'],
        ]);
        $record = RiderTrainingRecord::query()->create($data + ['rider_id' => $request->user()->id, 'status' => 'pending']);
        return response()->json(['message' => 'Training completion submitted for verification.', 'training_record' => $record->load('course:id,title')], 201);
    }

    public function submitInspection(Request $request): JsonResponse
    {
        $data = $request->validate([
            'inspected_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'odometer_reading' => ['nullable', 'integer', 'min:0', 'max:99999999'],
            'checklist' => ['required', 'array', 'min:3'],
            'checklist.brakes' => ['required', 'boolean'],
            'checklist.tyres' => ['required', 'boolean'],
            'checklist.lights' => ['required', 'boolean'],
            'checklist.mirrors' => ['sometimes', 'boolean'],
            'checklist.horn' => ['sometimes', 'boolean'],
            'checklist.helmet' => ['sometimes', 'boolean'],
            'rider_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $inspection = RiderVehicleInspection::query()->create($data + ['rider_id' => $request->user()->id, 'status' => 'pending']);
        return response()->json(['message' => 'Vehicle inspection submitted for operations review.', 'inspection' => $inspection], 201);
    }

    public function adminIndex(): JsonResponse
    {
        return response()->json([
            'compliance_summary' => [
                'expired_insurance' => RiderInsurancePolicy::query()->where('status', 'expired')->count(),
                'pending_documents' => RiderDocument::query()->where('status', 'pending')->count(),
                'expired_documents' => RiderDocument::query()->whereNotNull('expires_on')->whereDate('expires_on', '<', today())->count(),
                'documents_expiring_30_days' => RiderDocument::query()->whereNotNull('expires_on')->whereBetween('expires_on', [today(), today()->addDays(30)])->count(),
                'insurance_expiring_30_days' => RiderInsurancePolicy::query()->where('status', 'verified')->whereBetween('expires_on', [today(), today()->addDays(30)])->count(),
                'pending_insurance' => RiderInsurancePolicy::query()->where('status', 'pending')->count(),
                'open_claims' => RiderAccidentClaim::query()->whereIn('status', ['submitted', 'under_review'])->count(),
                'pending_training' => RiderTrainingRecord::query()->where('status', 'pending')->count(),
                'overdue_inspections' => RiderVehicleInspection::query()->whereNotNull('next_due_on')->whereDate('next_due_on', '<', today())->count(),
                'failed_inspections' => RiderVehicleInspection::query()->where('status', 'failed')->count(),
            ],
            'insurance_policies' => RiderInsurancePolicy::query()->with('rider:id,name,email')->latest()->paginate(30),
            'documents' => RiderDocument::query()->with('rider:id,name,email')->latest()->paginate(30),
            'accident_claims' => RiderAccidentClaim::query()->with(['rider:id,name,email','incident:id,incident_type'])->latest()->paginate(30),
            'courses' => RiderSafetyCourse::query()->latest()->get(),
            'training_records' => RiderTrainingRecord::query()->with(['rider:id,name,email','course:id,title'])->latest()->paginate(30),
            'vehicle_inspections' => RiderVehicleInspection::query()->with('rider:id,name,email')->latest('inspected_on')->paginate(30),
            'rider_options' => User::query()->whereHas('roles', fn ($q) => $q->where('code', 'rider'))
                ->whereHas('riderProfile', fn ($q) => $q->where('approval_status', 'approved'))
                ->orderBy('name')->get(['id','name','email']),
        ]);
    }

    public function reviewInsurance(Request $request, RiderInsurancePolicy $policy): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['verified','rejected'])], 'review_note' => ['nullable','string','max:2000']]);
        $policy->update($data + ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        return response()->json(['policy' => $policy->fresh()->load('rider:id,name,email')]);
    }

    public function reviewClaim(Request $request, RiderAccidentClaim $claim): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['under_review','approved','rejected','paid'])], 'review_note' => ['nullable','string','max:2000'], 'claim_reference' => ['sometimes','nullable','string','max:120', Rule::unique('rider_accident_claims','claim_reference')->ignore($claim->id)]]);
        if ($data['status'] === 'paid' && $claim->status !== 'approved') {
            throw ValidationException::withMessages(['status' => ['Only an approved claim can be marked paid. Record actual settlement evidence in the finance workflow.']]);
        }
        $claim->update($data + ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        return response()->json(['claim' => $claim->fresh()->load('rider:id,name,email')]);
    }

    public function createCourse(Request $request): JsonResponse
    {
        $data = $request->validate(['title' => ['required','string','max:180'], 'description' => ['nullable','string','max:3000'], 'validity_days' => ['nullable','integer','min:1','max:3650'], 'is_required' => ['sometimes','boolean']]);
        $course = RiderSafetyCourse::query()->create($data + ['is_required' => true, 'is_active' => true, 'created_by' => $request->user()->id]);
        return response()->json(['course' => $course], 201);
    }

    public function reviewTraining(Request $request, RiderTrainingRecord $record): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['verified','rejected'])], 'review_note' => ['nullable','string','max:2000']]);
        $record->update($data + ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        return response()->json(['training_record' => $record->fresh()->load(['rider:id,name,email','course:id,title'])]);
    }

    public function reviewInspection(Request $request, RiderVehicleInspection $inspection): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['passed','failed'])], 'next_due_on' => ['nullable','date_format:Y-m-d','after_or_equal:today'], 'review_note' => ['nullable','string','max:2000']]);
        $inspection->update($data + ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        return response()->json(['inspection' => $inspection->fresh()->load('rider:id,name,email')]);
    }
}

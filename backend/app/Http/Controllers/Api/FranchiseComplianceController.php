<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\City;
use App\Models\FranchiseAgreement;
use App\Models\FranchiseBranch;
use App\Models\FranchiseComplianceDocument;
use App\Models\FranchiseTerritory;
use App\Notifications\FranchiseComplianceReminder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class FranchiseComplianceController extends Controller
{
    private function ensureFranchise(Business $business): void
    {
        abort_unless($business->business_type === 'franchise' && $business->status === 'active', 404);
    }

    private function ensureOwner(Request $request, Business $business): void
    {
        abort_unless($request->user()->hasBusinessRole($business->id, 'franchise'), 403, 'Only the franchise owner can manage territory, compliance and agreements.');
    }

    public function index(Request $request, Business $business): JsonResponse
    {
        $this->ensureFranchise($business);
        $owner = $request->user()->hasBusinessRole($business->id, 'franchise');
        $territories = FranchiseTerritory::query()->where('franchise_business_id', $business->id)
            ->with(['country:id,name,code', 'city:id,name', 'reviewer:id,name'])
            ->withCount('branches')->orderByDesc('created_at')->get();
        $documents = FranchiseComplianceDocument::query()->where('franchise_business_id', $business->id)
            ->when(!$owner, fn ($q) => $q->whereHas('branch.staff', fn ($staff) => $staff->where('user_id', $request->user()->id)->where('status', 'active')))
            ->with(['branch:id,branch_name,branch_code', 'reviewer:id,name'])
            ->latest()->get()->map(function (FranchiseComplianceDocument $document): FranchiseComplianceDocument {
                $document->setAttribute('is_expired', $document->expires_on?->isBefore(now()->startOfDay()) ?? false);
                $document->setAttribute('expires_within_30_days', $document->expires_on && !$document->expires_on->isBefore(now()->startOfDay()) && $document->expires_on->diffInDays(now()->startOfDay()) <= 30);
                return $document;
            });
        $agreements = FranchiseAgreement::query()->where('franchise_business_id', $business->id)
            ->where('status', 'published')->orderByDesc('published_at')->get(['id', 'franchise_business_id', 'version', 'title', 'agreement_text', 'content_sha256', 'published_at', 'accepted_by', 'accepted_at']);
        $reminders = $request->user()->notifications()
            ->where('type', FranchiseComplianceReminder::class)
            ->latest()->limit(20)->get(['id', 'data', 'read_at', 'created_at']);

        return response()->json([
            'territories' => $territories,
            'documents' => $documents,
            'agreements' => $agreements,
            'reminders' => $reminders,
            'branches' => FranchiseBranch::query()->where('franchise_business_id', $business->id)->orderBy('branch_name')->get(['id', 'branch_name', 'branch_code', 'city_id']),
            'summary' => [
                'territories_pending' => $territories->where('status', 'pending_review')->count(),
                'territories_approved' => $territories->where('status', 'approved')->count(),
                'documents_pending' => $documents->where('status', 'pending_review')->count(),
                'documents_expired' => $documents->where('is_expired', true)->count(),
                'documents_expiring' => $documents->where('expires_within_30_days', true)->count(),
                'agreements_to_accept' => $agreements->whereNull('accepted_at')->count(),
            ],
        ]);
    }

    public function storeTerritory(Request $request, Business $business): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        $data = $request->validate([
            'country_id' => ['required', 'integer', Rule::exists('countries', 'id')->where('is_active', true)],
            'city_id' => ['required', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
            'territory_name' => ['required', 'string', 'max:160'],
            'area_description' => ['nullable', 'string', 'max:2000'],
            'postal_codes' => ['nullable', 'array', 'max:100'],
            'postal_codes.*' => ['string', 'max:20'],
        ]);
        abort_unless(City::query()->whereKey($data['city_id'])->where('country_id', $data['country_id'])->where('is_active', true)->exists(), 422, 'Selected city does not belong to the selected country.');
        $territory = DB::transaction(function () use ($request, $business, $data): FranchiseTerritory {
            City::query()->whereKey($data['city_id'])->lockForUpdate()->firstOrFail();
            $duplicate = FranchiseTerritory::query()->where('city_id', $data['city_id'])
                ->whereIn('status', ['pending_review', 'approved'])
                ->where('franchise_business_id', '!=', $business->id)->exists();
            abort_if($duplicate, 409, 'This city already has an exclusive territory request or approved franchise territory.');
            return FranchiseTerritory::query()->create([
                ...$data,
                'franchise_business_id' => $business->id,
                'status' => 'pending_review',
                'requested_by' => $request->user()->id,
            ]);
        });
        return response()->json(['territory' => $territory->load(['country:id,name,code', 'city:id,name']), 'message' => 'Territory request submitted for exclusivity review. Rights are not active until approval.'], 201);
    }

    public function assignBranchTerritory(Request $request, Business $business, FranchiseBranch $branch): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        abort_unless((int) $branch->franchise_business_id === (int) $business->id, 404);
        $data = $request->validate(['territory_id' => ['nullable', 'integer', Rule::exists('franchise_territories', 'id')->where('franchise_business_id', $business->id)->where('status', 'approved')]]);
        $territory = isset($data['territory_id']) ? FranchiseTerritory::query()->where('franchise_business_id', $business->id)->where('status', 'approved')->findOrFail($data['territory_id']) : null;
        if ($territory) {
            abort_unless((int) $territory->city_id === (int) $branch->city_id, 422, 'Branch and territory must belong to the same city.');
        }
        $branch->update(['territory_id' => $territory?->id]);
        return response()->json(['branch' => $branch->fresh(['city:id,name', 'territory:id,territory_name,status'])]);
    }

    public function uploadDocument(Request $request, Business $business): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('franchise_branches', 'id')->where('franchise_business_id', $business->id)],
            'document_type' => ['required', Rule::in(['business_license', 'branch_license', 'tax_registration', 'fire_safety', 'food_safety', 'insurance', 'lease_agreement', 'other'])],
            'document_title' => ['required', 'string', 'max:180'],
            'document_number' => ['nullable', 'string', 'max:120'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:issued_on'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $file = $request->file('file');
        $path = $file->store('franchise-compliance/'.$business->id, 'local');
        try {
            $document = FranchiseComplianceDocument::query()->create([
                ...collect($data)->except('file')->all(),
                'franchise_business_id' => $business->id,
                'file_path' => $path,
                'original_filename' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'file_size' => $file->getSize(),
                'status' => 'pending_review',
                'uploaded_by' => $request->user()->id,
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
        return response()->json(['document' => $document, 'message' => 'Compliance document uploaded to private storage for central verification.'], 201);
    }

    public function downloadDocument(Request $request, FranchiseComplianceDocument $document)
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);
        return Storage::disk('local')->download($document->file_path, $document->original_filename);
    }

    public function downloadBusinessDocument(Request $request, Business $business, FranchiseComplianceDocument $document)
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        abort_unless((int) $document->franchise_business_id === (int) $business->id, 404);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);
        return Storage::disk('local')->download($document->file_path, $document->original_filename);
    }

    public function adminIndex(): JsonResponse
    {
        $territories = FranchiseTerritory::query()->with(['franchise:id,name', 'country:id,name,code', 'city:id,name', 'requester:id,name', 'reviewer:id,name'])
            ->latest()->paginate(30, ['*'], 'territories_page');
        $documents = FranchiseComplianceDocument::query()->with(['franchise:id,name', 'branch:id,branch_name,branch_code', 'uploader:id,name', 'reviewer:id,name'])
            ->latest()->paginate(30, ['*'], 'documents_page');
        return response()->json([
            'territories' => $territories,
            'documents' => $documents,
            'franchises' => Business::query()->where('business_type', 'franchise')->where('status', 'active')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function reviewTerritory(Request $request, FranchiseTerritory $territory): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approved', 'rejected'])], 'review_note' => ['required', 'string', 'min:5', 'max:2000']]);
        $updated = DB::transaction(function () use ($request, $territory, $data): FranchiseTerritory {
            $locked = FranchiseTerritory::query()->lockForUpdate()->findOrFail($territory->id);
            City::query()->whereKey($locked->city_id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'pending_review', 409, 'Only pending territory requests can be reviewed.');
            if ($data['decision'] === 'approved') {
                $conflict = FranchiseTerritory::query()->where('city_id', $locked->city_id)->where('status', 'approved')
                    ->where('id', '!=', $locked->id)->exists();
                abort_if($conflict, 409, 'Another franchise already holds approved exclusive rights in this city.');
            }
            $locked->update(['status' => $data['decision'], 'review_note' => $data['review_note'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            return $locked->fresh(['franchise:id,name', 'country:id,name,code', 'city:id,name', 'reviewer:id,name']);
        });
        return response()->json(['territory' => $updated]);
    }

    public function reviewDocument(Request $request, FranchiseComplianceDocument $document): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['verified', 'rejected'])], 'review_note' => ['required', 'string', 'min:5', 'max:2000']]);
        $updated = DB::transaction(function () use ($request, $document, $data): FranchiseComplianceDocument {
            $locked = FranchiseComplianceDocument::query()->lockForUpdate()->findOrFail($document->id);
            abort_unless($locked->status === 'pending_review', 409, 'Only pending compliance documents can be reviewed.');
            if ($data['decision'] === 'verified' && $locked->expires_on && $locked->expires_on->isBefore(now()->startOfDay())) {
                abort(422, 'Expired documents cannot be verified.');
            }
            $locked->update(['status' => $data['decision'], 'review_note' => $data['review_note'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            return $locked->fresh(['franchise:id,name', 'branch:id,branch_name,branch_code', 'reviewer:id,name']);
        });
        return response()->json(['document' => $updated]);
    }

    public function publishAgreement(Request $request, Business $business): JsonResponse
    {
        $this->ensureFranchise($business);
        $data = $request->validate([
            'version' => ['required', 'string', 'max:40', Rule::unique('franchise_agreements', 'version')->where('franchise_business_id', $business->id)],
            'title' => ['required', 'string', 'max:180'],
            'agreement_text' => ['required', 'string', 'min:100', 'max:50000'],
        ]);
        $agreement = FranchiseAgreement::query()->create([
            'franchise_business_id' => $business->id,
            ...$data,
            'status' => 'published',
            'content_sha256' => hash('sha256', $data['agreement_text']),
            'published_at' => now(),
            'published_by' => $request->user()->id,
        ]);
        return response()->json(['agreement' => $agreement], 201);
    }

    public function acceptAgreement(Request $request, Business $business, FranchiseAgreement $agreement): JsonResponse
    {
        $this->ensureFranchise($business);
        $this->ensureOwner($request, $business);
        abort_unless((int) $agreement->franchise_business_id === (int) $business->id && $agreement->status === 'published', 404);
        abort_if(!hash_equals($agreement->content_sha256, hash('sha256', $agreement->agreement_text)), 409, 'Agreement content integrity check failed.');
        $accepted = DB::transaction(function () use ($request, $business, $agreement): FranchiseAgreement {
            $locked = FranchiseAgreement::query()->where('franchise_business_id', $business->id)->lockForUpdate()->findOrFail($agreement->id);
            abort_unless($locked->status === 'published', 404);
            abort_if($locked->accepted_at, 409, 'This agreement version has already been accepted.');
            abort_if(!hash_equals($locked->content_sha256, hash('sha256', $locked->agreement_text)), 409, 'Agreement content integrity check failed.');
            $locked->update([
                'accepted_by' => $request->user()->id,
                'accepted_at' => now(),
                'acceptance_ip' => $request->ip(),
                'acceptance_user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            ]);
            return $locked->fresh(['accepter:id,name']);
        });
        return response()->json(['agreement' => $accepted]);
    }
}

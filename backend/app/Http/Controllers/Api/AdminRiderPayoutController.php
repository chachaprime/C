<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderPayoutMethod;
use App\Models\RiderPayoutRequest;
use App\Models\RiderPayoutSetting;
use App\Services\RiderPayoutWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AdminRiderPayoutController extends Controller
{
    public function settings(): JsonResponse
    {
        return response()->json([
            'settings' => RiderPayoutSetting::query()->with('updater:id,name')->orderBy('currency_code')->get(),
            'notice' => 'Minimum withdrawal limits are configured per currency. No default limit is assumed.',
        ]);
    }

    public function saveSetting(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currency_code' => ['required', 'string', 'size:3', 'alpha'],
            'minimum_amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['currency_code'] = strtoupper($data['currency_code']);
        $data['is_active'] = $data['is_active'] ?? true;
        $data['updated_by'] = $request->user()->id;
        $setting = RiderPayoutSetting::query()->updateOrCreate(
            ['currency_code' => $data['currency_code']],
            $data,
        );

        return response()->json(['message' => 'Rider payout minimum updated.', 'setting' => $setting->load('updater:id,name')]);
    }

    public function methods(Request $request): JsonResponse
    {
        $methods = RiderPayoutMethod::query()->with(['rider:id,name,email', 'verifier:id,name'])
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest()->paginate(30);
        $methods->getCollection()->each(fn (RiderPayoutMethod $method) => $method->makeVisible(['destination_reference']));

        return response()->json(['data' => $methods]);
    }

    public function reviewMethod(Request $request, RiderPayoutMethod $method, RiderPayoutWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:verify,reject'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $updated = $service->reviewMethod($method->id, $request->user()->id, $data['decision'], $data['note'] ?? null);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $updated->load(['rider:id,name,email', 'verifier:id,name'])]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:requested,approved,processing,paid,rejected'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'rider_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $payoutPage = RiderPayoutRequest::query()->with(['rider:id,name,email', 'payoutMethod:id,method,beneficiary_name,destination_hint,status', 'reviewer:id,name', 'payer:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['currency_code'] ?? null, fn ($q, $currency) => $q->where('currency_code', strtoupper($currency)))
            ->when($filters['rider_id'] ?? null, fn ($q, $id) => $q->where('rider_id', $id))
            ->latest('requested_at')->paginate($filters['per_page'] ?? 25);
        $payoutPage->getCollection()->each(fn (RiderPayoutRequest $payout) => $payout->makeVisible(['destination_snapshot']));

        return response()->json([
            'data' => $payoutPage,
            'summary' => [
                'requested' => RiderPayoutRequest::query()->where('status', 'requested')->count(),
                'approved' => RiderPayoutRequest::query()->where('status', 'approved')->count(),
                'processing' => RiderPayoutRequest::query()->where('status', 'processing')->count(),
                'paid' => RiderPayoutRequest::query()->where('status', 'paid')->count(),
            ],
            'notice' => 'Payouts are not sent automatically. Mark paid only after an actual transfer and its reference have been confirmed.',
        ]);
    }

    public function show(RiderPayoutRequest $payout): JsonResponse
    {
        $payout->makeVisible(['destination_snapshot']);
        return response()->json(['data' => $payout->load([
            'rider:id,name,email', 'payoutMethod:id,method,beneficiary_name,destination_hint,status',
            'reviewer:id,name', 'payer:id,name', 'events.actor:id,name',
        ])]);
    }

    public function review(Request $request, RiderPayoutRequest $payout, RiderPayoutWorkflowService $service): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:2000']]);
        try {
            $updated = $service->review($payout->id, $request->user()->id, $data['decision'], $data['note'] ?? null);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $updated]);
    }

    public function processing(Request $request, RiderPayoutRequest $payout, RiderPayoutWorkflowService $service): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        try {
            $updated = $service->markProcessing($payout->id, $request->user()->id, $data['note'] ?? null);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $updated]);
    }

    public function paid(Request $request, RiderPayoutRequest $payout, RiderPayoutWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'transfer_reference' => ['required', 'string', 'min:3', 'max:191'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $updated = $service->markPaid($payout->id, $request->user()->id, $data['transfer_reference'], $data['note'] ?? null);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $updated]);
    }
}

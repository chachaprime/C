<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SellerPayoutRequest;
use App\Services\Payments\SellerPayoutAdministrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AdminSellerPayoutController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'business_id' => ['sometimes', 'integer', 'exists:businesses,id'],
            'status' => ['sometimes', 'in:requested,approved,processing,paid,rejected,failed,cancelled'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $payouts = SellerPayoutRequest::query()
            ->with(['business:id,name', 'requester:id,name,email', 'reviewer:id,name'])
            ->when($filters['business_id'] ?? null, fn ($query, int $id) => $query->where('business_id', $id))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['currency_code'] ?? null, fn ($query, string $currency) => $query->where('currency_code', strtoupper($currency)))
            ->when($filters['from'] ?? null, fn ($query, string $date) => $query->whereDate('requested_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, string $date) => $query->whereDate('requested_at', '<=', $date))
            ->latest('requested_at')
            ->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'data' => $payouts,
            'summary' => [
                'requested_count' => SellerPayoutRequest::query()->where('status', 'requested')->count(),
                'approved_count' => SellerPayoutRequest::query()->where('status', 'approved')->count(),
                'processing_count' => SellerPayoutRequest::query()->where('status', 'processing')->count(),
            ],
            'notice' => 'This is the administrative payout queue. A payout is not marked paid until a trusted provider adapter records its verified final outcome.',
        ]);
    }

    public function show(SellerPayoutRequest $sellerPayoutRequest): JsonResponse
    {
        return response()->json([
            'data' => $sellerPayoutRequest->load([
                'business:id,name',
                'requester:id,name,email',
                'reviewer:id,name',
                'walletAccount:id,business_id,currency_code,status',
                'events.actor:id,name',
            ]),
        ]);
    }

    public function review(
        Request $request,
        SellerPayoutRequest $sellerPayoutRequest,
        SellerPayoutAdministrationService $service,
    ): JsonResponse {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $payout = $service->review(
                $sellerPayoutRequest->id,
                $request->user()->id,
                $data['decision'],
                $data['note'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $payout->load(['business:id,name', 'reviewer:id,name'])]);
    }

    public function markProcessing(
        Request $request,
        SellerPayoutRequest $sellerPayoutRequest,
        SellerPayoutAdministrationService $service,
    ): JsonResponse {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);

        try {
            $payout = $service->markProcessing(
                $sellerPayoutRequest->id,
                $request->user()->id,
                $data['note'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $payout]);
    }
}

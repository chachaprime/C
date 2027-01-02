<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SellerPayoutRequest;
use App\Models\SellerWalletAccount;
use App\Services\Payments\SellerPayoutRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class SellerWalletController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $accounts = SellerWalletAccount::query()
            ->where('business_id', $business->id)
            ->orderBy('currency_code')
            ->get()
            ->map(fn (SellerWalletAccount $wallet): array => $this->accountSummary($wallet));

        return response()->json(['data' => $accounts]);
    }

    public function entries(Request $request, Business $business, SellerWalletAccount $wallet): JsonResponse
    {
        abort_unless((int) $wallet->business_id === (int) $business->id, 404);

        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'direction' => ['sometimes', 'in:credit,debit'],
        ]);

        $entries = $wallet->entries()
            ->when($validated['direction'] ?? null, fn ($query, string $direction) => $query->where('direction', $direction))
            ->latest('posted_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json($entries);
    }

    public function payouts(Request $request, Business $business): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', 'in:requested,approved,processing,paid,rejected,failed,cancelled'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
        ]);

        $payouts = SellerPayoutRequest::query()
            ->where('business_id', $business->id)
            ->when($validated['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($validated['currency_code'] ?? null, fn ($query, string $currency) => $query->where('currency_code', strtoupper($currency)))
            ->latest('requested_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json($payouts);
    }

    public function requestPayout(
        Request $request,
        Business $business,
        SellerPayoutRequestService $service
    ): JsonResponse {
        $validated = $request->validate([
            'wallet_account_id' => ['required', 'integer', 'exists:seller_wallet_accounts,id'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'payout_method' => ['nullable', 'string', 'max:32'],
            'destination_reference' => ['nullable', 'string', 'max:191'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $wallet = SellerWalletAccount::query()
            ->whereKey($validated['wallet_account_id'])
            ->where('business_id', $business->id)
            ->firstOrFail();

        try {
            $payout = $service->request(
                $wallet->id,
                (int) $validated['amount_minor'],
                $validated['idempotency_key'],
                $request->user()->id,
                $validated['payout_method'] ?? null,
                $validated['destination_reference'] ?? null,
            );

            if (!empty($validated['reason']) && $payout->wasRecentlyCreated) {
                $payout->forceFill(['reason' => $validated['reason']])->save();
            }
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $payout->fresh()], $payout->wasRecentlyCreated ? 201 : 200);
    }

    private function accountSummary(SellerWalletAccount $wallet): array
    {
        $credits = (int) $wallet->entries()->where('direction', 'credit')->sum('amount_minor');
        $debits = (int) $wallet->entries()->where('direction', 'debit')->sum('amount_minor');
        $reserved = (int) SellerPayoutRequest::query()
            ->where('wallet_account_id', $wallet->id)
            ->whereIn('status', ['requested', 'approved', 'processing'])
            ->sum('amount_minor');

        return [
            'id' => $wallet->id,
            'currency_code' => $wallet->currency_code,
            'status' => $wallet->status,
            'total_credits_minor' => $credits,
            'total_debits_minor' => $debits,
            'reserved_payouts_minor' => $reserved,
            'available_balance_minor' => $credits - $debits - $reserved,
            'updated_at' => $wallet->updated_at,
        ];
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderEarningEntry;
use App\Models\RiderPayoutMethod;
use App\Models\RiderPayoutRequest;
use App\Models\RiderPayoutSetting;
use App\Services\RiderPayoutWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RiderPayoutController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $riderId = $request->user()->id;
        $methods = RiderPayoutMethod::query()->where('rider_id', $riderId)
            ->latest()->get(['id', 'currency_code', 'method', 'beneficiary_name', 'destination_hint', 'status', 'review_note', 'created_at']);
        $payouts = RiderPayoutRequest::query()->where('rider_id', $riderId)
            ->latest('requested_at')->paginate(20);
        $currencies = RiderPayoutSetting::query()->where('is_active', true)->orderBy('currency_code')->get([
            'currency_code', 'minimum_amount_minor',
        ]);

        $earned = RiderEarningEntry::query()->where('rider_id', $riderId)
            ->where('entry_type', 'credit')->where('status', 'available')
            ->select('currency_code')->selectRaw('SUM(amount_minor) as earned_minor')
            ->groupBy('currency_code')->orderBy('currency_code')->get();
        $balances = $earned->map(function ($row) use ($riderId) {
            $reserved = (int) RiderPayoutRequest::query()->where('rider_id', $riderId)
                ->where('currency_code', $row->currency_code)
                ->whereIn('status', ['requested', 'approved', 'processing'])->sum('amount_minor');
            $paid = (int) RiderPayoutRequest::query()->where('rider_id', $riderId)
                ->where('currency_code', $row->currency_code)->where('status', 'paid')->sum('amount_minor');

            return [
                'currency_code' => $row->currency_code,
                'earned_minor' => (int) $row->earned_minor,
                'reserved_minor' => $reserved,
                'paid_minor' => $paid,
                'available_minor' => (int) $row->earned_minor - $reserved - $paid,
            ];
        })->values();

        return response()->json([
            'methods' => $methods,
            'payouts' => $payouts,
            'settings' => $currencies,
            'balances' => $balances,
            'notice' => 'Payout requests reserve earnings. Funds are only marked paid after an administrator records the real transfer reference.',
        ]);
    }

    public function storeMethod(Request $request, RiderPayoutWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'currency_code' => ['required', 'string', 'size:3', 'alpha'],
            'method' => ['required', 'in:bank_transfer,mobile_wallet'],
            'beneficiary_name' => ['required', 'string', 'max:160'],
            'destination_reference' => ['required', 'string', 'min:4', 'max:191'],
        ]);
        $method = $service->createMethod($request->user()->id, $data);

        return response()->json([
            'message' => 'Payout destination saved securely and submitted for administrator verification.',
            'method' => $method->only(['id', 'currency_code', 'method', 'beneficiary_name', 'destination_hint', 'status', 'created_at']),
        ], 201);
    }

    public function request(Request $request, RiderPayoutWorkflowService $service): JsonResponse
    {
        $data = $request->validate([
            'payout_method_id' => ['required', 'integer', 'exists:rider_payout_methods,id'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $payout = $service->request(
                $request->user()->id,
                (int) $data['payout_method_id'],
                (int) $data['amount_minor'],
                $data['idempotency_key'],
                $data['reason'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Withdrawal request submitted. The requested amount is reserved pending review.',
            'payout' => $payout,
        ], $payout->wasRecentlyCreated ? 201 : 200);
    }
}

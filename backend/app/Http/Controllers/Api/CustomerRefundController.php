<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PaymentRefundRequest;
use App\Services\Payments\PaymentRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CustomerRefundController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(PaymentRefundRequest::query()
            ->where('requested_by', $request->user()->id)
            ->with('order:id,order_number,status,payment_status')
            ->latest('requested_at')->paginate(20));
    }

    public function store(Request $request, Order $order, PaymentRefundService $refunds): JsonResponse
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id, 404);
        $data = $request->validate([
            'amount_minor' => ['required','integer','min:1'],
            'reason_code' => ['required','string','max:64'],
            'reason' => ['nullable','string','max:1000'],
            'idempotency_key' => ['required','string','max:128'],
        ]);

        $attempt = PaymentAttempt::query()->where('order_id', $order->id)
            ->where('status', 'succeeded')->latest('completed_at')->latest('id')->first();
        if (! $attempt) {
            return response()->json(['message' => 'No successfully settled payment is available for refund on this order.'], 422);
        }

        try {
            $refund = $refunds->request(
                (int) $attempt->id,
                (int) $data['amount_minor'],
                strtoupper((string) $attempt->currency_code),
                $data['idempotency_key'],
                (int) $request->user()->id,
                $data['reason_code'],
                $data['reason'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['refund' => $refund], $refund->wasRecentlyCreated ? 201 : 200);
    }
}

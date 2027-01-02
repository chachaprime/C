<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerPaymentAttemptHistoryController extends Controller
{
    public function index(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);

        $attempts = $order->paymentAttempts()
            ->select([
                'id', 'order_id', 'provider_code', 'environment', 'amount_minor',
                'currency_code', 'status', 'expires_at', 'provider_updated_at',
                'completed_at', 'created_at', 'updated_at',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($attempt): array => [
                'id' => $attempt->id,
                'provider_code' => $attempt->provider_code,
                'environment' => $attempt->environment,
                'amount_minor' => $attempt->amount_minor,
                'currency_code' => $attempt->currency_code,
                'status' => $attempt->status->value,
                'expires_at' => $attempt->expires_at?->toISOString(),
                'provider_updated_at' => $attempt->provider_updated_at?->toISOString(),
                'completed_at' => $attempt->completed_at?->toISOString(),
                'created_at' => $attempt->created_at?->toISOString(),
                'updated_at' => $attempt->updated_at?->toISOString(),
            ]);

        return response()->json(['data' => $attempts]);
    }
}

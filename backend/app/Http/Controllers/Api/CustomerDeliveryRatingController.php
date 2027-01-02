<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeliveryAssignment;
use App\Models\Order;
use App\Models\RiderDeliveryRating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerDeliveryRatingController extends Controller
{
    public function store(Request $request, Order $order): JsonResponse
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id, 404);

        $data = $request->validate([
            'delivery_assignment_id' => ['required', 'integer'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:1200'],
        ]);

        $delivery = DeliveryAssignment::query()
            ->where('order_id', $order->id)
            ->where('id', $data['delivery_assignment_id'])
            ->firstOrFail();

        if ($delivery->status !== 'delivered' || ! $delivery->proof_submitted_at) {
            throw ValidationException::withMessages([
                'delivery_assignment_id' => ['You can rate a delivery only after its proof of delivery has been recorded.'],
            ]);
        }

        $rating = RiderDeliveryRating::query()->firstOrCreate(
            ['delivery_assignment_id' => $delivery->id],
            [
                'order_id' => $order->id,
                'customer_id' => $request->user()->id,
                'rider_id' => $delivery->rider_id,
                'rating' => $data['rating'],
                'comment' => $data['comment'] ?? null,
                'status' => 'pending',
            ]
        );

        if (! $rating->wasRecentlyCreated) {
            throw ValidationException::withMessages([
                'delivery_assignment_id' => ['Feedback has already been submitted for this delivery.'],
            ]);
        }

        return response()->json([
            'message' => 'Thank you. Your delivery feedback has been submitted for moderation.',
            'rating' => $rating->only(['id', 'delivery_assignment_id', 'rating', 'comment', 'status', 'created_at']),
        ], 201);
    }
}

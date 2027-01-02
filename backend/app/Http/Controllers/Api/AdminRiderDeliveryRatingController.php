<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderDeliveryRating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminRiderDeliveryRatingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = RiderDeliveryRating::query()->with([
            'rider:id,name', 'customer:id,name', 'order:id,order_number',
            'deliveryAssignment:id,tracking_code',
            'moderator:id,name',
        ])->latest();

        if ($request->filled('status') && in_array($request->string('status')->toString(), ['pending', 'published', 'hidden'], true)) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('rider_id')) {
            $query->where('rider_id', $request->integer('rider_id'));
        }

        return response()->json($query->paginate(30));
    }

    public function moderate(Request $request, RiderDeliveryRating $rating): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['published', 'hidden'])],
            'moderation_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $rating->update([
            'status' => $data['status'],
            'moderation_note' => $data['moderation_note'] ?? null,
            'moderated_by' => $request->user()->id,
            'moderated_at' => now(),
        ]);

        return response()->json([
            'message' => 'Delivery feedback moderation saved.',
            'rating' => $rating->fresh()->load(['rider:id,name', 'customer:id,name', 'order:id,order_number', 'moderator:id,name']),
        ]);
    }
}

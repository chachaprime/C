<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReport;
use App\Models\ProductReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CustomerProductFeedbackController extends Controller
{
    public function review(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'order_item_id' => ['required', 'integer'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'body' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        $item = OrderItem::query()->whereKey($data['order_item_id'])
            ->where('product_id', $product->id)
            ->whereHas('order', fn ($q) => $q->where('user_id', $request->user()->id)->where('status', 'delivered'))
            ->first();
        if (! $item) {
            throw ValidationException::withMessages(['order_item_id' => ['A delivered purchase of this product is required to submit a review.']]);
        }

        $review = ProductReview::query()->firstOrCreate(
            ['user_id' => $request->user()->id, 'order_item_id' => $item->id],
            ['product_id' => $product->id, 'rating' => $data['rating'], 'title' => $data['title'] ?? null, 'body' => $data['body'] ?? null, 'status' => 'pending']
        );
        if (! $review->wasRecentlyCreated) {
            throw ValidationException::withMessages(['order_item_id' => ['A review has already been submitted for this purchased item.']]);
        }

        return response()->json(['message' => 'Your verified-purchase review has been submitted for moderation.', 'review' => $review], 201);
    }

    public function report(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'in:counterfeit,misleading,prohibited,unsafe,wrong_category,other'],
            'details' => ['sometimes', 'nullable', 'string', 'max:3000'],
        ]);
        $report = ProductReport::query()->create([
            'product_id' => $product->id,
            'user_id' => $request->user()?->id,
            'reason' => $data['reason'],
            'details' => $data['details'] ?? null,
        ]);
        return response()->json(['message' => 'Thank you. Your product report has been sent to the moderation team.', 'report_id' => $report->id], 201);
    }
}

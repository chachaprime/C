<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BusinessWorkspaceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $businessQuery = $request->user()
            ->businesses();

        if ($request->query('scope') === 'official') {
            $businessQuery->where('businesses.official_store_code', 'chacha');
        }

        $businesses = $businessQuery
            ->withCount('members')
            ->orderBy('name')
            ->get(['businesses.id', 'businesses.name', 'businesses.slug', 'businesses.business_type', 'businesses.status', 'businesses.official_store_code'])
            ->map(function (Business $business): array {
                $products = $business->products();
                $orders = Order::query()
                    ->whereHas('items.product', fn ($query) => $query->where('business_id', $business->id));

                return [
                    'id' => $business->id,
                    'name' => $business->name,
                    'slug' => $business->slug,
                    'business_type' => $business->business_type,
                    'status' => $business->status,
                    'official_store_code' => $business->official_store_code,
                    'is_official' => $business->is_official,
                    'members_count' => $business->members_count,
                    'products_count' => (clone $products)->count(),
                    'active_products_count' => (clone $products)->where('status', 'active')->count(),
                    'orders_count' => (clone $orders)->count(),
                    'open_orders_count' => (clone $orders)->whereHas('items', fn ($items) => $items
                        ->whereHas('product', fn ($product) => $product->where('business_id', $business->id))
                        ->whereNotIn('fulfillment_status', ['delivered', 'cancelled']))->count(),
                ];
            });

        return response()->json(['data' => $businesses]);
    }
}

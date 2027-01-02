<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductLabelController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        abort_unless(in_array($business->business_type, ['supplier', 'factory', 'distributor', 'seller'], true), 404);
        $products = Product::query()
            ->where('business_id', $business->id)
            ->whereIn('status', ['active', 'draft'])
            ->select(['id', 'name', 'slug', 'sku', 'price', 'currency_code', 'stock_quantity', 'status', 'approval_status'])
            ->orderBy('name')
            ->paginate(min(max((int) $request->query('per_page', 48), 1), 100));
        return response()->json($products);
    }
}

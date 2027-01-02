<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\InventoryMovement;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SellerInventoryController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $products = Product::query()
            ->where('business_id', $business->id)
            ->when($request->query('low_stock') === '1', fn ($query) => $query->where('stock_quantity', '<=', 5))
            ->with(['variants' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('stock_quantity')
            ->orderBy('name')
            ->paginate(30);

        $movements = InventoryMovement::query()
            ->where('business_id', $business->id)
            ->with(['product:id,name,sku', 'user:id,name'])
            ->latest()
            ->limit(25)
            ->get();

        return response()->json([
            'products' => $products,
            'movements' => $movements,
            'low_stock_count' => Product::query()
                ->where('business_id', $business->id)
                ->where('stock_quantity', '<=', 5)
                ->count(),
            'out_of_stock_count' => Product::query()
                ->where('business_id', $business->id)
                ->where('stock_quantity', 0)
                ->count(),
        ]);
    }

    public function adjust(Request $request, Business $business, Product $product): JsonResponse
    {
        abort_unless((int) $product->business_id === (int) $business->id, 404);
        abort_if($product->variants()->where('is_active', true)->exists(), 422, 'Use variant-level warehouse stock controls for products with active variants.');

        $data = $request->validate([
            'movement_type' => ['required', Rule::in(['in', 'out', 'set'])],
            'quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if ($data['movement_type'] !== 'set' && $data['quantity'] < 1) {
            return response()->json(['message' => 'Quantity must be at least 1 for stock in or stock out.'], 422);
        }

        $result = DB::transaction(function () use ($business, $product, $data, $request): array {
            $locked = Product::query()
                ->where('business_id', $business->id)
                ->lockForUpdate()
                ->findOrFail($product->id);

            $before = (int) $locked->stock_quantity;
            $change = match ($data['movement_type']) {
                'in' => (int) $data['quantity'],
                'out' => -(int) $data['quantity'],
                default => (int) $data['quantity'] - $before,
            };
            $after = $before + $change;

            if ($after < 0) {
                abort(422, 'Insufficient stock. Stock cannot become negative.');
            }
            if ($after > 4294967295) {
                abort(422, 'Stock quantity exceeds the supported limit.');
            }

            $locked->update(['stock_quantity' => $after]);
            $movement = InventoryMovement::query()->create([
                'business_id' => $business->id,
                'product_id' => $locked->id,
                'user_id' => $request->user()->id,
                'movement_type' => $data['movement_type'],
                'quantity_change' => $change,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'reason' => $data['reason'] ?? null,
            ]);

            return ['product' => $locked->fresh(), 'movement' => $movement];
        });

        return response()->json($result);
    }
}

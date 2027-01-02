<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductPriceTier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SellerProductPriceTierController extends Controller
{
    public function index(Business $business, Product $product): JsonResponse
    {
        $this->assertProductBelongsToBusiness($business, $product);

        return response()->json([
            'minimum_order_quantity' => $product->minimum_order_quantity,
            'currency_code' => $product->currency_code,
            'data' => $product->priceTiers()->get(),
        ]);
    }

    public function sync(Request $request, Business $business, Product $product): JsonResponse
    {
        $this->assertProductBelongsToBusiness($business, $product);

        $validated = $request->validate([
            'tiers' => ['present', 'array', 'max:20'],
            'tiers.*.minimum_quantity' => ['required', 'integer', 'min:1', 'max:4294967295', 'distinct'],
            'tiers.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999999'],
        ]);

        $minimumOrderQuantity = (int) $product->minimum_order_quantity;
        foreach ($validated['tiers'] as $tier) {
            if ((int) $tier['minimum_quantity'] < $minimumOrderQuantity) {
                return response()->json([
                    'message' => 'Every price tier quantity must be at least the product minimum order quantity ('.$minimumOrderQuantity.').',
                    'errors' => ['tiers' => ['A price tier is below the product minimum order quantity.']],
                ], 422);
            }
            if ((float) $tier['unit_price'] > (float) $product->price) {
                return response()->json([
                    'message' => 'Tier prices cannot exceed the product retail price.',
                    'errors' => ['tiers' => ['A tier price is above the product retail price.']],
                ], 422);
            }
        }

        $tiers = DB::transaction(function () use ($product, $validated) {
            $quantities = collect($validated['tiers'])->pluck('minimum_quantity')->map(fn ($value) => (int) $value)->all();
            foreach ($validated['tiers'] as $tier) {
                $existing = ProductPriceTier::withTrashed()
                    ->where('product_id', $product->id)
                    ->where('minimum_quantity', (int) $tier['minimum_quantity'])
                    ->first();

                if ($existing) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }
                    $existing->update(['unit_price' => $tier['unit_price']]);
                } else {
                    ProductPriceTier::query()->create([
                        'product_id' => $product->id,
                        'minimum_quantity' => (int) $tier['minimum_quantity'],
                        'unit_price' => $tier['unit_price'],
                    ]);
                }
            }

            $obsolete = ProductPriceTier::query()->where('product_id', $product->id);
            if ($quantities !== []) {
                $obsolete->whereNotIn('minimum_quantity', $quantities);
            }
            $obsolete->delete();

            return $product->priceTiers()->get();
        });

        return response()->json(['data' => $tiers]);
    }

    private function assertProductBelongsToBusiness(Business $business, Product $product): void
    {
        abort_unless((int) $product->business_id === (int) $business->id, 404);
    }
}

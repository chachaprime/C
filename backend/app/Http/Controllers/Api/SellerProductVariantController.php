<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SellerProductVariantController extends Controller
{
    public function index(Business $business, Product $product): JsonResponse
    {
        $this->assertProductBelongsToBusiness($business, $product);

        return response()->json([
            'data' => $product->variants()->get(),
        ]);
    }

    public function store(Request $request, Business $business, Product $product): JsonResponse
    {
        $this->assertProductBelongsToBusiness($business, $product);

        $variant = DB::transaction(function () use ($request, $business, $product): ProductVariant {
            $lockedProduct = Product::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($product->id);
            $variant = $lockedProduct->variants()->create($this->validated($request));
            $lockedProduct->update(['stock_quantity' => $lockedProduct->variants()->sum('stock_quantity')]);

            return $variant;
        });

        return response()->json(['data' => $variant], 201);
    }

    public function update(
        Request $request,
        Business $business,
        Product $product,
        ProductVariant $variant
    ): JsonResponse {
        $this->assertVariantBelongsToProduct($business, $product, $variant);

        $variant = DB::transaction(function () use ($request, $business, $product, $variant): ProductVariant {
            $lockedProduct = Product::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($product->id);
            $lockedVariant = $lockedProduct->variants()->lockForUpdate()->findOrFail($variant->id);
            $lockedVariant->update($this->validated($request, $lockedVariant));
            $lockedProduct->update(['stock_quantity' => $lockedProduct->variants()->sum('stock_quantity')]);

            return $lockedVariant->fresh();
        });

        return response()->json(['data' => $variant]);
    }

    public function destroy(Business $business, Product $product, ProductVariant $variant): JsonResponse
    {
        $this->assertVariantBelongsToProduct($business, $product, $variant);

        DB::transaction(function () use ($business, $product, $variant): void {
            $lockedProduct = Product::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($product->id);
            $lockedVariant = $lockedProduct->variants()->lockForUpdate()->findOrFail($variant->id);
            $lockedVariant->delete();
            $lockedProduct->update(['stock_quantity' => $lockedProduct->variants()->sum('stock_quantity')]);
        });

        return response()->json(['message' => 'Product variant archived.']);
    }

    private function validated(Request $request, ?ProductVariant $variant = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'sku' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('product_variants', 'sku')->ignore($variant?->id),
            ],
            'attributes' => ['nullable', 'array', 'max:20'],
            'attributes.*' => ['string', 'max:100'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'image_path' => ['nullable', 'string', 'max:2048'],
            'is_active' => ['required', 'boolean'],
        ]);
    }

    private function assertProductBelongsToBusiness(Business $business, Product $product): void
    {
        abort_unless((int) $product->business_id === (int) $business->id, 404);
    }

    private function assertVariantBelongsToProduct(
        Business $business,
        Product $product,
        ProductVariant $variant
    ): void {
        $this->assertProductBelongsToBusiness($business, $product);
        abort_unless((int) $variant->product_id === (int) $product->id, 404);
    }
}

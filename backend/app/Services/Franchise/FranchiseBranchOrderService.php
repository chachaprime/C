<?php

namespace App\Services\Franchise;

use App\Http\Controllers\Api\WarehouseController;
use App\Models\Business;
use App\Models\FranchiseBranch;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WarehouseVariantStock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FranchiseBranchOrderService
{
    public function resolveBranch(Product $product, int $destinationCityId, bool $lock = true): ?FranchiseBranch
    {
        $isFranchise = DB::table('businesses')->where('id', $product->business_id)
            ->where('business_type', 'franchise')->exists();

        if (!$isFranchise) {
            return null;
        }

        $query = FranchiseBranch::query()
            ->where('franchise_business_id', $product->business_id)
            ->where('city_id', $destinationCityId)
            ->where('status', 'active')
            ->whereHas('warehouse', fn ($q) => $q->where('business_id', $product->business_id)->where('is_active', true))
            ->orderBy('id');
        $branches = $lock ? $query->lockForUpdate()->get() : $query->get();

        if ($branches->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => ["No active CHACHA franchise branch serves the selected delivery city for {$product->name}."],
            ]);
        }

        if ($branches->count() !== 1) {
            throw ValidationException::withMessages([
                'items' => ["More than one active franchise branch serves this city for {$product->name}. Central branch routing must be resolved before checkout."],
            ]);
        }

        return $branches->first();
    }

    public function availableQuantity(Product $product, ?ProductVariant $variant, ?FranchiseBranch $branch): int
    {
        if ($branch === null) {
            return (int) ($variant?->stock_quantity ?? $product->stock_quantity);
        }

        if ($variant) {
            return (int) (WarehouseVariantStock::query()
                ->where('warehouse_id', $branch->warehouse_id)
                ->where('product_id', $product->id)
                ->where('product_variant_id', $variant->id)
                ->value('quantity') ?? 0);
        }

        return (int) (WarehouseStock::query()
            ->where('warehouse_id', $branch->warehouse_id)
            ->where('product_id', $product->id)
            ->value('quantity') ?? 0);
    }

    public function reserve(
        Request $request,
        Product $product,
        ?ProductVariant $variant,
        ?FranchiseBranch $branch,
        int $quantity,
        string $orderNumber,
    ): void {
        if ($branch === null) {
            $product->decrement('stock_quantity', $quantity);
            if ($variant) {
                $variant->decrement('stock_quantity', $quantity);
            }
            return;
        }

        $business = Business::query()->where('business_type', 'franchise')->findOrFail($branch->franchise_business_id);
        $warehouse = Warehouse::query()->where('business_id', $business->id)
            ->where('is_active', true)->findOrFail($branch->warehouse_id);

        $request->merge([
            'movement_type' => 'dispatch',
            'quantity' => $quantity,
            'reference' => 'ORDER-'.$orderNumber,
            'notes' => 'Customer checkout branch reservation. Order '.$orderNumber.'.',
        ]);

        if ($variant) {
            app(WarehouseController::class)->moveVariant($request, $business, $warehouse, $product, $variant);
            return;
        }

        app(WarehouseController::class)->move($request, $business, $warehouse, $product);
    }
}

<?php

namespace App\\Http\\Controllers\\Api;

use App\\Http\\Controllers\\Controller;
use App\\Models\\Business;
use App\\Models\\Product;
use App\\Models\\ProductVariant;
use App\\Models\\Warehouse;
use App\\Models\\WarehouseSerialUnit;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Validation\\Rule;
use Illuminate\\Validation\\ValidationException;

class WarehouseSerialController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $filters = $request->validate([
            'warehouse_id' => ['sometimes', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)],
            'product_id' => ['sometimes', 'integer', Rule::exists('products', 'id')->where('business_id', $business->id)],
            'status' => ['sometimes', Rule::in(['in_stock', 'dispatched', 'in_transit', 'returned', 'quarantined', 'retired'])],
            'search' => ['sometimes', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $serials = WarehouseSerialUnit::query()->where('business_id', $business->id)
            ->when(isset($filters['warehouse_id']), fn ($q) => $q->where('warehouse_id', $filters['warehouse_id']))
            ->when(isset($filters['product_id']), fn ($q) => $q->where('product_id', $filters['product_id']))
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['search']), fn ($q) => $q->where('serial_number', 'like', '%'.$filters['search'].'%'))
            ->with(['product:id,name,sku', 'variant:id,name,sku', 'warehouse:id,name,code', 'batch:id,batch_number'])
            ->latest('id')->paginate($filters['per_page'] ?? 30);

        return response()->json($serials);
    }

    public function registerOpeningStock(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('business_id', $business->id)],
            'product_variant_id' => ['sometimes', 'nullable', 'integer'],
            'warehouse_stock_batch_id' => ['sometimes', 'nullable', 'integer'],
            'serial_numbers' => ['required', 'array', 'min:1', 'max:500'],
            'serial_numbers.*' => ['required', 'string', 'min:1', 'max:160', 'distinct:ignore_case'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);

        $serials = DB::transaction(function () use ($request, $business, $data) {
            $warehouse = Warehouse::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($data['warehouse_id']);
            $product = Product::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($data['product_id']);
            $variant = null;
            if (!empty($data['product_variant_id'])) {
                $variant = ProductVariant::query()->where('product_id', $product->id)->where('is_active', true)
                    ->lockForUpdate()->findOrFail($data['product_variant_id']);
            }

            $batch = null;
            if (!empty($data['warehouse_stock_batch_id'])) {
                $batch = DB::table('warehouse_stock_batches')->where('id', $data['warehouse_stock_batch_id'])
                    ->where('business_id', $business->id)->where('warehouse_id', $warehouse->id)
                    ->where('product_id', $product->id)->lockForUpdate()->first();
                abort_unless($batch, 404);
                if ((int) ($batch->product_variant_id ?? 0) !== (int) ($variant?->id ?? 0)) {
                    throw ValidationException::withMessages(['warehouse_stock_batch_id' => ['The batch does not belong to the selected product variant.']]);
                }
            }

            $stockQuantity = $variant
                ? (int) DB::table('warehouse_variant_stocks')->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->lockForUpdate()->value('quantity')
                : (int) DB::table('warehouse_stocks')->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->lockForUpdate()->value('quantity');

            $query = WarehouseSerialUnit::query()->where('business_id', $business->id)
                ->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)
                ->where('status', 'in_stock');
            $variant ? $query->where('product_variant_id', $variant->id) : $query->whereNull('product_variant_id');
            $alreadyRegistered = (int) $query->count();
            $requested = count($data['serial_numbers']);
            if ($alreadyRegistered + $requested > $stockQuantity) {
                throw ValidationException::withMessages(['serial_numbers' => ['Serial count cannot exceed the currently available warehouse quantity. This action registers existing stock; it does not change stock quantities.']]);
            }

            $created = [];
            foreach ($data['serial_numbers'] as $serialNumber) {
                $serial = WarehouseSerialUnit::query()->create([
                    'business_id' => $business->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'warehouse_id' => $warehouse->id,
                    'warehouse_stock_batch_id' => $batch->id ?? null,
                    'serial_number' => trim($serialNumber),
                    'status' => 'in_stock',
                    'received_at' => now(),
                ]);
                $serial->events()->create([
                    'business_id' => $business->id,
                    'actor_id' => $request->user()->id,
                    'event_type' => 'opening_balance_registered',
                    'from_warehouse_id' => null,
                    'to_warehouse_id' => $warehouse->id,
                    'reference' => $data['reference'] ?? null,
                    'metadata' => ['source' => 'existing_stock_registration'],
                ]);
                $created[] = $serial;
            }

            return collect($created);
        }, attempts: 3);

        return response()->json(['registered_count' => $serials->count(), 'serials' => $serials], 201);
    }
}

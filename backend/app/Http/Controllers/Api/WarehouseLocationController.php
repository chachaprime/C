<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Models\WarehouseStockBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WarehouseLocationController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $locations = WarehouseLocation::query()->where('business_id', $business->id)
            ->with('warehouse:id,name,code')
            ->withCount(['batches as occupied_batch_count' => fn ($query) => $query->where('quantity_remaining', '>', 0)])
            ->withSum(['batches as occupied_units' => fn ($query) => $query->where('quantity_remaining', '>', 0)], 'quantity_remaining')
            ->orderBy('warehouse_id')->orderBy('code')->get();

        $unassigned = WarehouseStockBatch::query()->where('business_id', $business->id)
            ->whereNull('warehouse_location_id')->where('quantity_remaining', '>', 0)
            ->with(['warehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku'])
            ->orderBy('received_at')->get();

        $warehouses = Warehouse::query()->where('business_id', $business->id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']);

        return response()->json(['warehouses' => $warehouses, 'locations' => $locations, 'unassigned_batches' => $unassigned]);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'code' => ['required', 'string', 'max:60'],
            'zone' => ['nullable', 'string', 'max:80'],
            'aisle' => ['nullable', 'string', 'max:40'],
            'rack' => ['nullable', 'string', 'max:40'],
            'shelf' => ['nullable', 'string', 'max:40'],
            'bin' => ['nullable', 'string', 'max:40'],
            'capacity_units' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
        ]);
        $location = WarehouseLocation::query()->create([...$data, 'business_id' => $business->id, 'is_active' => true]);
        return response()->json(['location' => $location->load('warehouse:id,name,code')], 201);
    }

    public function putaway(Request $request, Business $business, Warehouse $warehouse, WarehouseStockBatch $batch): JsonResponse
    {
        abort_unless((int) $warehouse->business_id === (int) $business->id && (int) $batch->business_id === (int) $business->id && (int) $batch->warehouse_id === (int) $warehouse->id, 404);
        $data = $request->validate([
            'warehouse_location_id' => ['nullable', 'integer', Rule::exists('warehouse_locations', 'id')->where('business_id', $business->id)->where('warehouse_id', $warehouse->id)->where('is_active', true)],
        ]);

        $result = DB::transaction(function () use ($business, $warehouse, $batch, $data): array {
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $lockedBatch = WarehouseStockBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ((int) $lockedBatch->quantity_remaining < 1) {
                abort(422, 'A depleted batch cannot be assigned to a storage location.');
            }
            $location = null;
            if (!empty($data['warehouse_location_id'])) {
                $location = WarehouseLocation::query()->where('business_id', $business->id)
                    ->where('warehouse_id', $warehouse->id)->where('is_active', true)
                    ->lockForUpdate()->findOrFail($data['warehouse_location_id']);
                if ($location->capacity_units !== null) {
                    $occupied = (int) WarehouseStockBatch::query()->where('warehouse_location_id', $location->id)
                        ->where('id', '!=', $lockedBatch->id)->where('quantity_remaining', '>', 0)->sum('quantity_remaining');
                    if ($occupied + (int) $lockedBatch->quantity_remaining > (int) $location->capacity_units) {
                        abort(422, 'The selected storage location does not have enough unit capacity.');
                    }
                }
            }
            $lockedBatch->update(['warehouse_location_id' => $location?->id]);
            return ['batch' => $lockedBatch->fresh()->load(['warehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku']), 'location' => $location];
        });

        return response()->json(['message' => $result['location'] ? 'Batch putaway location saved.' : 'Batch removed from its storage location.', ...$result]);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WarehouseVariantStock;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockBatch;
use App\Models\WarehouseStockAudit;
use App\Models\WarehouseStockAuditItem;
use App\Models\WarehouseTransfer;
use App\Models\WarehouseTransferEvent;
use App\Services\Inventory\InventoryDispatchCostingService;
use App\Services\Inventory\InventoryDispatchReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WarehouseController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $warehouses = Warehouse::query()->where('business_id', $business->id)
            ->withCount('stocks')->with([
                'stocks' => fn ($query) => $query->with('product:id,name,sku,stock_quantity')->orderBy('id'),
                'variantStocks' => fn ($query) => $query
                    ->with(['product:id,name,sku,stock_quantity', 'variant:id,name,sku,stock_quantity', 'batches'])
                    ->orderBy('id'),
            ])
            ->orderBy('name')->get();

        foreach ($warehouses as $warehouse) {
            foreach ($warehouse->stocks as $stock) {
                $stock->setRelation('batches', WarehouseStockBatch::query()
                    ->where('warehouse_id', $stock->warehouse_id)
                    ->where('product_id', $stock->product_id)
                    ->orderByRaw('expiry_date IS NULL')
                    ->orderBy('expiry_date')
                    ->orderBy('received_at')
                    ->get());
            }
        }

        $movements = WarehouseMovement::query()->where('business_id', $business->id)
            ->with(['warehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku', 'user:id,name'])
            ->latest()->limit(30)->get();

        $transfers = WarehouseTransfer::query()->where('business_id', $business->id)
            ->with(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku', 'requester:id,name', 'reviewer:id,name', 'receiver:id,name', 'discrepancyResolver:id,name', 'events'])
            ->latest()->limit(50)->get();

        return response()->json(['warehouses' => $warehouses, 'movements' => $movements, 'transfers' => $transfers]);
    }

    public function movementReport(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['sometimes', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)],
            'product_id' => ['sometimes', 'integer', Rule::exists('products', 'id')->where('business_id', $business->id)],
            'product_variant_id' => ['sometimes', 'integer', Rule::exists('product_variants', 'id')],
            'movement_type' => ['sometimes', 'string', Rule::in(['receive', 'dispatch', 'customer_return', 'production_receipt', 'transfer_in', 'transfer_out', 'audit_adjustment'])],
            'reference' => ['sometimes', 'string', 'max:120'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $movements = WarehouseMovement::query()
            ->where('business_id', $business->id)
            ->when(isset($data['warehouse_id']), fn ($query) => $query->where('warehouse_id', $data['warehouse_id']))
            ->when(isset($data['product_id']), fn ($query) => $query->where('product_id', $data['product_id']))
            ->when(isset($data['product_variant_id']), fn ($query) => $query->where('product_variant_id', $data['product_variant_id']))
            ->when(isset($data['movement_type']), fn ($query) => $query->where('movement_type', $data['movement_type']))
            ->when(isset($data['reference']), fn ($query) => $query->where('reference', 'like', '%'.$data['reference'].'%'))
            ->when(isset($data['from']), fn ($query) => $query->whereDate('created_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($query) => $query->whereDate('created_at', '<=', $data['to']))
            ->with(['warehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku', 'user:id,name'])
            ->latest()
            ->paginate($data['per_page'] ?? 30);

        return response()->json($movements);
    }

    public function exportMovementReport(Request $request, Business $business)
    {
        $data = $request->validate([
            'warehouse_id' => ['sometimes', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)],
            'product_id' => ['sometimes', 'integer', Rule::exists('products', 'id')->where('business_id', $business->id)],
            'product_variant_id' => ['sometimes', 'integer', Rule::exists('product_variants', 'id')],
            'movement_type' => ['sometimes', 'string', Rule::in(['receive', 'dispatch', 'customer_return', 'production_receipt', 'transfer_in', 'transfer_out', 'audit_adjustment'])],
            'reference' => ['sometimes', 'string', 'max:120'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $query = WarehouseMovement::query()->where('business_id', $business->id)
            ->when(isset($data['warehouse_id']), fn ($builder) => $builder->where('warehouse_id', $data['warehouse_id']))
            ->when(isset($data['product_id']), fn ($builder) => $builder->where('product_id', $data['product_id']))
            ->when(isset($data['product_variant_id']), fn ($builder) => $builder->where('product_variant_id', $data['product_variant_id']))
            ->when(isset($data['movement_type']), fn ($builder) => $builder->where('movement_type', $data['movement_type']))
            ->when(isset($data['reference']), fn ($builder) => $builder->where('reference', 'like', '%'.$data['reference'].'%'))
            ->when(isset($data['from']), fn ($builder) => $builder->whereDate('created_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($builder) => $builder->whereDate('created_at', '<=', $data['to']))
            ->with(['warehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku', 'user:id,name'])
            ->oldest();

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                return;
            }
            fwrite($output, "\\xEF\\xBB\\xBF");
            fputcsv($output, ['Date', 'Warehouse', 'Warehouse Code', 'Product', 'SKU', 'Variant', 'Variant SKU', 'Movement', 'Change', 'Before', 'After', 'Reference', 'User', 'Notes']);
            $query->chunk(500, function ($movements) use ($output): void {
                foreach ($movements as $movement) {
                    fputcsv($output, [
                        $movement->created_at?->toISOString(),
                        $movement->warehouse?->name,
                        $movement->warehouse?->code,
                        $movement->product?->name,
                        $movement->product?->sku,
                        $movement->variant?->name,
                        $movement->variant?->sku,
                        $movement->movement_type,
                        $movement->quantity_change,
                        $movement->quantity_before,
                        $movement->quantity_after,
                        $movement->reference,
                        $movement->user?->name,
                        $movement->notes,
                    ]);
                }
            });
            fclose($output);
        }, 'chacha-warehouse-movements.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function audits(Request $request, Business $business): JsonResponse
    {
        $audits = WarehouseStockAudit::query()->where('business_id', $business->id)
            ->with(['warehouse:id,name,code', 'starter:id,name', 'completer:id,name'])
            ->withCount('items')->latest()->paginate(20);

        return response()->json($audits);
    }

    public function startAudit(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $audit = DB::transaction(function () use ($request, $business, $data): WarehouseStockAudit {
            Warehouse::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($data['warehouse_id']);
            $alreadyOpen = WarehouseStockAudit::query()->where('warehouse_id', $data['warehouse_id'])
                ->where('status', 'in_progress')->exists();
            if ($alreadyOpen) {
                abort(422, 'This warehouse already has an active stock audit.');
            }
            $audit = WarehouseStockAudit::query()->create([
                'business_id' => $business->id,
                'warehouse_id' => $data['warehouse_id'],
                'started_by' => $request->user()->id,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => 'in_progress',
            ]);
            $stocks = WarehouseStock::query()->where('warehouse_id', $data['warehouse_id'])
                ->get()->keyBy('product_id');
            $variantStocks = WarehouseVariantStock::query()->where('warehouse_id', $data['warehouse_id'])
                ->get()->keyBy('product_variant_id');
            $products = Product::query()->where('business_id', $business->id)
                ->with(['variants' => fn ($query) => $query->where('is_active', true)])
                ->get(['id']);
            foreach ($products as $product) {
                if ($product->variants->isNotEmpty()) {
                    foreach ($product->variants as $variant) {
                        $audit->items()->create([
                            'product_id' => $product->id,
                            'product_variant_id' => $variant->id,
                            'inventory_key' => 'variant:'.$variant->id,
                            'system_quantity' => (int) ($variantStocks->get($variant->id)?->quantity ?? 0),
                        ]);
                    }
                    continue;
                }

                $audit->items()->create([
                    'product_id' => $product->id,
                    'inventory_key' => 'product:'.$product->id,
                    'system_quantity' => (int) ($stocks->get($product->id)?->quantity ?? 0),
                ]);
            }
            return $audit;
        });

        return response()->json($audit->load(['warehouse:id,name,code', 'items.product:id,name,sku', 'items.variant:id,name,sku']), 201);
    }

    public function showAudit(Request $request, Business $business, WarehouseStockAudit $audit): JsonResponse
    {
        abort_unless((int) $audit->business_id === (int) $business->id, 404);
        return response()->json($audit->load(['warehouse:id,name,code', 'items.product:id,name,sku', 'items.variant:id,name,sku', 'starter:id,name', 'completer:id,name']));
    }

    public function countAuditItem(Request $request, Business $business, WarehouseStockAudit $audit, WarehouseStockAuditItem $item): JsonResponse
    {
        abort_unless((int) $audit->business_id === (int) $business->id && (int) $item->audit_id === (int) $audit->id, 404);
        abort_unless($audit->status === 'in_progress', 422, 'This stock audit is already completed.');
        $data = $request->validate(['counted_quantity' => ['required', 'integer', 'min:0', 'max:4294967295']]);

        $item->update([
            'counted_quantity' => $data['counted_quantity'],
            'counted_by' => $request->user()->id,
            'counted_at' => now(),
        ]);

        return response()->json(['item' => $item->fresh()->load(['product:id,name,sku', 'variant:id,name,sku'])]);
    }

    public function completeAudit(Request $request, Business $business, WarehouseStockAudit $audit): JsonResponse
    {
        abort_unless((int) $audit->business_id === (int) $business->id, 404);
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:500']]);

        $completed = DB::transaction(function () use ($request, $business, $audit, $data): WarehouseStockAudit {
            Warehouse::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($audit->warehouse_id);
            $lockedAudit = WarehouseStockAudit::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($audit->id);
            if ($lockedAudit->status !== 'in_progress') {
                abort(422, 'This stock audit has already been completed.');
            }
            $items = $lockedAudit->items()->lockForUpdate()->get();
            if ($items->isEmpty()) {
                abort(422, 'There are no stock records in this audit.');
            }
            if ($items->contains(fn ($item) => $item->counted_quantity === null)) {
                abort(422, 'Count every audit item before completing reconciliation.');
            }

            foreach ($items as $item) {
                $product = Product::query()->where('business_id', $business->id)
                    ->lockForUpdate()->findOrFail($item->product_id);
                $before = (int) $item->system_quantity;
                $after = (int) $item->counted_quantity;
                $difference = $after - $before;

                if ($item->product_variant_id) {
                    $variant = ProductVariant::query()->where('product_id', $product->id)
                        ->lockForUpdate()->findOrFail($item->product_variant_id);
                    $stock = WarehouseVariantStock::query()->firstOrCreate(
                        ['warehouse_id' => $lockedAudit->warehouse_id, 'product_variant_id' => $variant->id],
                        ['product_id' => $product->id, 'quantity' => 0]
                    );
                    $stock = WarehouseVariantStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
                    $current = (int) $stock->quantity;
                    $difference = $after - $current;
                    if ($difference === 0) {
                        continue;
                    }
                    $variantAfter = (int) $variant->stock_quantity + $difference;
                    $productAfter = (int) $product->stock_quantity + $difference;
                    if ($variantAfter < 0 || $variantAfter > 4294967295 || $productAfter < 0 || $productAfter > 4294967295) {
                        abort(422, 'Variant reconciliation would make overall stock invalid.');
                    }
                    $stock->update(['quantity' => $after]);
                    $variant->update(['stock_quantity' => $variantAfter]);
                    $product->update(['stock_quantity' => $productAfter]);
                    WarehouseMovement::query()->create([
                        'business_id' => $business->id,
                        'warehouse_id' => $lockedAudit->warehouse_id,
                        'product_id' => $product->id,
                        'product_variant_id' => $variant->id,
                        'user_id' => $request->user()->id,
                        'movement_type' => 'audit_adjustment',
                        'quantity_change' => $difference,
                        'quantity_before' => $current,
                        'quantity_after' => $after,
                        'reference' => $lockedAudit->reference ?: 'AUDIT-'.$lockedAudit->id,
                        'notes' => 'Variant stock reconciliation audit #'.$lockedAudit->id,
                    ]);
                    continue;
                }

                $stock = WarehouseStock::query()->firstOrCreate(
                    ['warehouse_id' => $lockedAudit->warehouse_id, 'product_id' => $product->id],
                    ['quantity' => 0]
                );
                $stock = WarehouseStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
                $current = (int) $stock->quantity;
                $difference = $after - $current;
                if ($difference === 0) {
                    continue;
                }
                $productAfter = (int) $product->stock_quantity + $difference;
                if ($productAfter < 0 || $productAfter > 4294967295) {
                    abort(422, 'Reconciliation would make overall product stock invalid.');
                }
                $stock->update(['quantity' => $after]);
                $product->update(['stock_quantity' => $productAfter]);
                WarehouseMovement::query()->create([
                    'business_id' => $business->id,
                    'warehouse_id' => $lockedAudit->warehouse_id,
                    'product_id' => $product->id,
                    'user_id' => $request->user()->id,
                    'movement_type' => 'audit_adjustment',
                    'quantity_change' => $difference,
                    'quantity_before' => $current,
                    'quantity_after' => $after,
                    'reference' => $lockedAudit->reference ?: 'AUDIT-'.$lockedAudit->id,
                    'notes' => 'Stock reconciliation audit #'.$lockedAudit->id,
                ]);
            }

            $lockedAudit->status = 'completed';
            $lockedAudit->completed_by = $request->user()->id;
            $lockedAudit->completed_at = now();
            if (!empty($data['notes'])) {
                $lockedAudit->notes = trim(($lockedAudit->notes ? $lockedAudit->notes.' ' : '').$data['notes']);
            }
            $lockedAudit->save();
            return $lockedAudit->fresh()->load(['warehouse:id,name,code', 'items.product:id,name,sku', 'items.variant:id,name,sku']);
        });

        return response()->json(['audit' => $completed]);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique('warehouses', 'code')->where('business_id', $business->id)],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:120'],
        ]);

        $warehouse = Warehouse::query()->create([
            ...$data,
            'business_id' => $business->id,
            'code' => strtoupper($data['code']),
            'is_active' => true,
        ]);

        return response()->json($warehouse, 201);
    }

    public function requestTransfer(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'from_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'to_warehouse_id' => ['required', 'integer', 'different:from_warehouse_id', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('business_id', $business->id)],
            'product_variant_id' => ['sometimes', 'nullable', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if (! empty($data['product_variant_id'])) {
            $variant = ProductVariant::query()
                ->where('product_id', $data['product_id'])
                ->where('is_active', true)
                ->find($data['product_variant_id']);
            if (! $variant) {
                throw ValidationException::withMessages([
                    'product_variant_id' => ['Select an active variant belonging to this product.'],
                ]);
            }
        }

        $transfer = DB::transaction(function () use ($data, $business, $request): WarehouseTransfer {
            $created = WarehouseTransfer::query()->create([
                ...$data,
                'business_id' => $business->id,
                'requested_by' => $request->user()->id,
                'status' => 'pending',
            ]);
            $created->events()->create([
                'actor_id' => $request->user()->id,
                'event_type' => 'requested',
                'from_status' => null,
                'to_status' => 'pending',
                'note' => $data['notes'] ?? 'Warehouse transfer requested.',
            ]);
            return $created;
        });

        return response()->json($transfer->load(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku', 'requester:id,name', 'events']), 201);
    }

    public function reviewTransfer(Request $request, Business $business, WarehouseTransfer $transfer): JsonResponse
    {
        abort_unless((int) $transfer->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $result = DB::transaction(function () use ($request, $business, $transfer, $data): WarehouseTransfer {
            $locked = WarehouseTransfer::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($transfer->id);
            if ($locked->status !== 'pending') {
                abort(422, 'Only pending transfers can be reviewed.');
            }
            $previousStatus = $locked->status;

            if ($data['decision'] === 'approve') {
                Warehouse::query()->where('business_id', $business->id)
                    ->whereIn('id', [$locked->from_warehouse_id, $locked->to_warehouse_id])
                    ->orderBy('id')->lockForUpdate()->get();
                $auditInProgress = WarehouseStockAudit::query()
                    ->whereIn('warehouse_id', [$locked->from_warehouse_id, $locked->to_warehouse_id])
                    ->where('status', 'in_progress')->exists();
                if ($auditInProgress) {
                    abort(422, 'Warehouse transfers are paused while a stock audit is in progress.');
                }
                $product = Product::query()->where('business_id', $business->id)
                    ->lockForUpdate()->findOrFail($locked->product_id);
                $quantity = (int) $locked->quantity;

                if ($locked->product_variant_id) {
                    $variant = ProductVariant::query()
                        ->where('product_id', $product->id)
                        ->lockForUpdate()
                        ->findOrFail($locked->product_variant_id);
                    $source = WarehouseVariantStock::query()->firstOrCreate(
                        ['warehouse_id' => $locked->from_warehouse_id, 'product_variant_id' => $variant->id],
                        ['product_id' => $product->id, 'quantity' => 0]
                    );
                    $source = WarehouseVariantStock::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
                    $destination = WarehouseVariantStock::query()->firstOrCreate(
                        ['warehouse_id' => $locked->to_warehouse_id, 'product_variant_id' => $variant->id],
                        ['product_id' => $product->id, 'quantity' => 0]
                    );
                    $destination = WarehouseVariantStock::query()->whereKey($destination->id)->lockForUpdate()->firstOrFail();

                    $sourceBefore = (int) $source->quantity;
                    $destinationBefore = (int) $destination->quantity;
                    if ($sourceBefore < $quantity) {
                        abort(422, 'Source warehouse does not have enough variant stock to approve this transfer.');
                    }
                    if ($destinationBefore + $quantity > 4294967295) {
                        abort(422, 'Destination warehouse variant stock would exceed the supported limit.');
                    }

                    $sourceAfter = $sourceBefore - $quantity;
                    $destinationAfter = $destinationBefore + $quantity;
                    $source->update(['quantity' => $sourceAfter]);
                    $destination->update(['quantity' => $destinationAfter]);

                    $remainingToTransfer = $quantity;
                    $sourceBatches = WarehouseStockBatch::query()
                        ->where('warehouse_id', $locked->from_warehouse_id)
                        ->where('product_variant_id', $variant->id)
                        ->where('quantity_remaining', '>', 0)
                        ->orderByRaw('expiry_date IS NULL')
                        ->orderBy('expiry_date')
                        ->orderBy('received_at')
                        ->lockForUpdate()->get();
                    $trackedBatchQuantity = (int) $sourceBatches->sum('quantity_remaining');
                    $legacyBatchQuantity = max(0, $sourceBefore - $trackedBatchQuantity);

                    foreach ($sourceBatches as $batch) {
                        if ($remainingToTransfer === 0) {
                            break;
                        }
                        $take = min($remainingToTransfer, (int) $batch->quantity_remaining);
                        $batch->decrement('quantity_remaining', $take);
                        $existingDestinationBatch = WarehouseStockBatch::query()
                            ->where('warehouse_id', $locked->to_warehouse_id)
                            ->where('product_id', $product->id)
                            ->where('batch_number', $batch->batch_number)
                            ->lockForUpdate()->first();
                        if ($existingDestinationBatch && (int) $existingDestinationBatch->product_variant_id !== (int) $variant->id) {
                            abort(422, 'Destination warehouse has the same batch number assigned to a different stock item.');
                        }
                        $destinationBatch = $existingDestinationBatch ?: WarehouseStockBatch::query()->create([
                            'business_id' => $business->id,
                            'warehouse_id' => $locked->to_warehouse_id,
                            'product_id' => $product->id,
                            'product_variant_id' => $variant->id,
                            'batch_number' => $batch->batch_number,
                            'expiry_date' => $batch->expiry_date,
                            'quantity_received' => 0,
                            'quantity_remaining' => 0,
                            'received_at' => now(),
                        ]);
                        $destinationBatch = WarehouseStockBatch::query()
                            ->whereKey($destinationBatch->id)->lockForUpdate()->firstOrFail();
                        $destinationBatch->increment('quantity_received', $take);
                        $destinationBatch->increment('quantity_remaining', $take);
                        $remainingToTransfer -= $take;
                    }

                    if ($remainingToTransfer > $legacyBatchQuantity) {
                        abort(422, 'Transfer quantity exceeds available tracked and legacy variant batches.');
                    }

                    foreach ([
                        [$locked->from_warehouse_id, 'transfer_out', -$quantity, $sourceBefore, $sourceAfter],
                        [$locked->to_warehouse_id, 'transfer_in', $quantity, $destinationBefore, $destinationAfter],
                    ] as [$warehouseId, $movementType, $change, $before, $after]) {
                        WarehouseMovement::query()->create([
                            'business_id' => $business->id,
                            'warehouse_id' => $warehouseId,
                            'product_id' => $product->id,
                            'product_variant_id' => $variant->id,
                            'user_id' => $request->user()->id,
                            'movement_type' => $movementType,
                            'quantity_change' => $change,
                            'quantity_before' => $before,
                            'quantity_after' => $after,
                            'reference' => $locked->reference ?: 'TRANSFER-'.$locked->id,
                            'notes' => 'Variant warehouse transfer #'.$locked->id,
                        ]);
                    }
                } else {
                    $source = WarehouseStock::query()->firstOrCreate(
                        ['warehouse_id' => $locked->from_warehouse_id, 'product_id' => $product->id],
                        ['quantity' => 0]
                    );
                    $source = WarehouseStock::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
                    $destination = WarehouseStock::query()->firstOrCreate(
                        ['warehouse_id' => $locked->to_warehouse_id, 'product_id' => $product->id],
                        ['quantity' => 0]
                    );
                    $destination = WarehouseStock::query()->whereKey($destination->id)->lockForUpdate()->firstOrFail();

                    $sourceBefore = (int) $source->quantity;
                    $destinationBefore = (int) $destination->quantity;
                    if ($sourceBefore < $quantity) {
                        abort(422, 'Source warehouse does not have enough stock to approve this transfer.');
                    }
                    if ($destinationBefore + $quantity > 4294967295) {
                        abort(422, 'Destination warehouse stock would exceed the supported limit.');
                    }

                    $sourceAfter = $sourceBefore - $quantity;
                    $destinationAfter = $destinationBefore + $quantity;
                    $source->update(['quantity' => $sourceAfter]);
                    $destination->update(['quantity' => $destinationAfter]);

                    $remainingToTransfer = $quantity;
                    $sourceBatches = WarehouseStockBatch::query()
                        ->where('warehouse_id', $locked->from_warehouse_id)
                        ->where('product_id', $product->id)
                        ->whereNull('product_variant_id')
                        ->where('quantity_remaining', '>', 0)
                        ->orderByRaw('expiry_date IS NULL')
                        ->orderBy('expiry_date')
                        ->orderBy('received_at')
                        ->lockForUpdate()->get();
                    $trackedBatchQuantity = (int) $sourceBatches->sum('quantity_remaining');
                    $legacyBatchQuantity = max(0, $sourceBefore - $trackedBatchQuantity);

                    foreach ($sourceBatches as $batch) {
                        if ($remainingToTransfer === 0) {
                            break;
                        }
                        $take = min($remainingToTransfer, (int) $batch->quantity_remaining);
                        $batch->decrement('quantity_remaining', $take);
                        $existingDestinationBatch = WarehouseStockBatch::query()
                            ->where('warehouse_id', $locked->to_warehouse_id)
                            ->where('product_id', $product->id)
                            ->where('batch_number', $batch->batch_number)
                            ->lockForUpdate()->first();
                        if ($existingDestinationBatch && $existingDestinationBatch->product_variant_id !== null) {
                            abort(422, 'Destination warehouse has the same batch number assigned to a different stock item.');
                        }
                        $destinationBatch = $existingDestinationBatch ?: WarehouseStockBatch::query()->create([
                            'business_id' => $business->id,
                            'warehouse_id' => $locked->to_warehouse_id,
                            'product_id' => $product->id,
                            'batch_number' => $batch->batch_number,
                            'expiry_date' => $batch->expiry_date,
                            'quantity_received' => 0,
                            'quantity_remaining' => 0,
                            'received_at' => now(),
                        ]);
                        $destinationBatch = WarehouseStockBatch::query()
                            ->whereKey($destinationBatch->id)->lockForUpdate()->firstOrFail();
                        $destinationBatch->increment('quantity_received', $take);
                        $destinationBatch->increment('quantity_remaining', $take);
                        $remainingToTransfer -= $take;
                    }

                    if ($remainingToTransfer > $legacyBatchQuantity) {
                        abort(422, 'Transfer quantity exceeds available tracked and legacy batches.');
                    }

                    foreach ([
                        [$locked->from_warehouse_id, 'transfer_out', -$quantity, $sourceBefore, $sourceAfter],
                        [$locked->to_warehouse_id, 'transfer_in', $quantity, $destinationBefore, $destinationAfter],
                    ] as [$warehouseId, $movementType, $change, $before, $after]) {
                        WarehouseMovement::query()->create([
                            'business_id' => $business->id,
                            'warehouse_id' => $warehouseId,
                            'product_id' => $product->id,
                            'user_id' => $request->user()->id,
                            'movement_type' => $movementType,
                            'quantity_change' => $change,
                            'quantity_before' => $before,
                            'quantity_after' => $after,
                            'reference' => $locked->reference ?: 'TRANSFER-'.$locked->id,
                            'notes' => 'Warehouse transfer #'.$locked->id,
                        ]);
                    }
                }

                $locked->status = 'approved';
                $locked->completed_at = now();
            } else {
                $locked->status = 'rejected';
            }

            $locked->reviewed_by = $request->user()->id;
            $locked->review_notes = $data['review_notes'] ?? null;
            $locked->reviewed_at = now();
            $locked->save();
            $locked->events()->create([
                'actor_id' => $request->user()->id,
                'event_type' => $data['decision'] === 'approve' ? 'approved' : 'rejected',
                'from_status' => $previousStatus,
                'to_status' => $locked->status,
                'note' => $data['review_notes'] ?? ($data['decision'] === 'approve' ? 'Transfer approved and stock balances updated.' : 'Transfer rejected.'),
                'metadata' => ['decision' => $data['decision'], 'quantity' => (int) $locked->quantity],
            ]);

            return $locked->fresh()->load(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku', 'requester:id,name', 'reviewer:id,name', 'events']);
        });

        return response()->json(['transfer' => $result]);
    }

    public function resolveTransferDiscrepancy(Request $request, Business $business, WarehouseTransfer $transfer): JsonResponse
    {
        abort_unless((int) $transfer->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'resolution_note' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $updated = DB::transaction(function () use ($request, $business, $transfer, $data): WarehouseTransfer {
            $locked = WarehouseTransfer::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($transfer->id);
            if ($locked->logistics_status !== 'discrepancy' || $locked->discrepancy_resolved_at !== null) {
                throw ValidationException::withMessages([
                    'transfer' => ['Only unresolved receipt discrepancies can be resolved.'],
                ]);
            }

            $locked->update([
                'discrepancy_resolution_note' => $data['resolution_note'],
                'discrepancy_resolved_by' => $request->user()->id,
                'discrepancy_resolved_at' => now(),
            ]);
            $locked->events()->create([
                'actor_id' => $request->user()->id,
                'event_type' => 'discrepancy_resolved',
                'from_status' => 'discrepancy',
                'to_status' => 'discrepancy',
                'note' => $data['resolution_note'],
                'metadata' => [
                    'expected_quantity' => (int) $locked->quantity,
                    'received_quantity' => (int) $locked->received_quantity,
                    'stock_adjustment_posted' => false,
                ],
            ]);

            return $locked->fresh()->load([
                'fromWarehouse:id,name,code', 'toWarehouse:id,name,code',
                'product:id,name,sku', 'receiver:id,name',
                'discrepancyResolver:id,name', 'events',
            ]);
        });

        return response()->json([
            'message' => 'Receipt discrepancy review recorded. Warehouse stock was not adjusted by this action.',
            'transfer' => $updated,
        ]);
    }

    public function dispatchTransfer(Request $request, Business $business, WarehouseTransfer $transfer): JsonResponse
    {
        abort_unless((int) $transfer->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'dispatch_reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:1500'],
        ]);

        $updated = DB::transaction(function () use ($request, $business, $transfer, $data): WarehouseTransfer {
            $locked = WarehouseTransfer::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($transfer->id);
            if ($locked->status !== 'approved' || $locked->logistics_status !== 'not_started') {
                throw ValidationException::withMessages(['transfer' => ['Only approved transfers awaiting dispatch can be dispatched.']]);
            }
            $locked->update([
                'logistics_status' => 'in_transit',
                'dispatch_reference' => $data['dispatch_reference'] ?? null,
                'dispatched_at' => now(),
            ]);
            $locked->events()->create([
                'actor_id' => $request->user()->id,
                'event_type' => 'dispatched',
                'from_status' => 'ready',
                'to_status' => 'in_transit',
                'note' => $data['note'] ?? 'Transfer dispatched from source warehouse.',
                'metadata' => ['dispatch_reference' => $data['dispatch_reference'] ?? null],
            ]);
            return $locked->fresh()->load(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku', 'events']);
        });

        return response()->json(['transfer' => $updated, 'message' => 'Transfer dispatch recorded. Destination warehouse can now confirm receipt.']);
    }

    public function receiveTransfer(Request $request, Business $business, WarehouseTransfer $transfer): JsonResponse
    {
        abort_unless((int) $transfer->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'proof_photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'recipient_name' => ['required', 'string', 'max:160'],
            'received_quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'note' => ['nullable', 'string', 'max:1500'],
            'discrepancy_note' => ['nullable', 'string', 'max:1500'],
        ]);
        if ((int) $data['received_quantity'] !== (int) $transfer->quantity && empty($data['discrepancy_note'])) {
            throw ValidationException::withMessages(['discrepancy_note' => ['Explain the quantity difference before submitting receipt.']]);
        }

        $photoPath = $request->file('proof_photo')->store('warehouse-transfer-proofs', 'public');
        try {
            $updated = DB::transaction(function () use ($request, $business, $transfer, $data, $photoPath): WarehouseTransfer {
                $locked = WarehouseTransfer::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($transfer->id);
                if ($locked->status !== 'approved' || $locked->logistics_status !== 'in_transit') {
                    throw ValidationException::withMessages(['transfer' => ['Only dispatched transfers can be received.']]);
                }
                $expected = (int) $locked->quantity;
                $received = (int) $data['received_quantity'];
                $discrepancy = $received !== $expected;
                $locked->update([
                    'logistics_status' => $discrepancy ? 'discrepancy' : 'received',
                    'received_at' => now(),
                    'received_by' => $request->user()->id,
                    'recipient_name' => $data['recipient_name'],
                    'received_quantity' => $received,
                    'proof_photo_path' => $photoPath,
                    'receiving_note' => $data['note'] ?? null,
                    'discrepancy_note' => $data['discrepancy_note'] ?? null,
                ]);
                $locked->events()->create([
                    'actor_id' => $request->user()->id,
                    'event_type' => $discrepancy ? 'receipt_discrepancy' : 'received',
                    'from_status' => 'in_transit',
                    'to_status' => $locked->logistics_status,
                    'note' => $data['note'] ?? ($discrepancy ? 'Receipt recorded with quantity discrepancy.' : 'Destination warehouse receipt confirmed.'),
                    'metadata' => ['expected_quantity' => $expected, 'received_quantity' => $received, 'recipient_name' => $data['recipient_name'], 'proof_photo_path' => $photoPath, 'discrepancy_note' => $data['discrepancy_note'] ?? null],
                ]);
                return $locked->fresh()->load(['fromWarehouse:id,name,code', 'toWarehouse:id,name,code', 'product:id,name,sku', 'variant:id,name,sku', 'receiver:id,name', 'events']);
            });
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($photoPath);
            throw $exception;
        }

        return response()->json([
            'message' => $updated->logistics_status === 'received' ? 'Warehouse receipt and proof saved.' : 'Receipt saved with a quantity discrepancy for review.',
            'transfer' => $updated,
            'proof_photo_url' => Storage::disk('public')->url($photoPath),
        ]);
    }

    public function returnInspections(Request $request, Business $business, Warehouse $warehouse): JsonResponse
    {
        abort_unless((int) $warehouse->business_id === (int) $business->id, 404);
        $rows = DB::table('warehouse_return_inspections')->where('business_id', $business->id)
            ->where('warehouse_id', $warehouse->id)->orderByDesc('id')->paginate(30);
        return response()->json($rows);
    }

    public function createReturnInspection(Request $request, Business $business, Warehouse $warehouse): JsonResponse
    {
        abort_unless((int) $warehouse->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'original_dispatch_movement_id' => ['required', 'integer', 'exists:warehouse_movements,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'return_reference' => ['required', 'string', 'max:120', Rule::unique('warehouse_return_inspections', 'return_reference')->where('business_id', $business->id)],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $inspection = DB::transaction(function () use ($request, $business, $warehouse, $data): object {
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $dispatch = WarehouseMovement::query()->whereKey($data['original_dispatch_movement_id'])
                ->where('business_id', $business->id)->where('warehouse_id', $warehouse->id)
                ->where('movement_type', 'dispatch')->lockForUpdate()->firstOrFail();
            $returned = (int) DB::table('inventory_dispatch_returns')->where('original_dispatch_movement_id', $dispatch->id)->sum('quantity_returned');
            $pending = (int) DB::table('warehouse_return_inspections')->where('original_dispatch_movement_id', $dispatch->id)->where('status', 'pending')->sum('quantity');
            abort_if($returned + $pending + (int) $data['quantity'] > abs((int) $dispatch->quantity_change), 422, 'Return quantity exceeds the unreturned dispatched quantity.');
            $id = DB::table('warehouse_return_inspections')->insertGetId([
                'business_id' => $business->id, 'warehouse_id' => $warehouse->id,
                'original_dispatch_movement_id' => $dispatch->id,
                'return_reference' => $data['return_reference'], 'quantity' => $data['quantity'],
                'reason' => $data['reason'], 'status' => 'pending',
                'received_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return DB::table('warehouse_return_inspections')->where('id', $id)->first();
        }, attempts: 3);

        return response()->json(['inspection' => $inspection], 201);
    }

    public function reviewReturnInspection(Request $request, Business $business, Warehouse $warehouse, int $inspection): JsonResponse
    {
        abort_unless((int) $warehouse->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['restock', 'reject'])],
            'condition' => ['required', Rule::in(['sealed', 'opened_usable', 'damaged', 'expired', 'contaminated'])],
            'review_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $result = DB::transaction(function () use ($request, $business, $warehouse, $inspection, $data): array {
            $row = DB::table('warehouse_return_inspections')->where('id', $inspection)
                ->where('business_id', $business->id)->where('warehouse_id', $warehouse->id)
                ->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless($row->status === 'pending', 422, 'This return inspection has already been reviewed.');
            $restockable = in_array($data['condition'], ['sealed', 'opened_usable'], true);
            abort_if($data['decision'] === 'restock' && ! $restockable, 422, 'Damaged, expired, or contaminated goods cannot be restocked.');
            $movement = null;
            if ($data['decision'] === 'restock') {
                $internalRequest = Request::create('/', 'POST', [
                    'original_dispatch_movement_id' => $row->original_dispatch_movement_id,
                    'quantity' => $row->quantity,
                    'return_reference' => $row->return_reference,
                    'notes' => 'Inspection '.$row->id.'; condition '.$data['condition'].'. '.($data['review_notes'] ?? ''),
                ]);
                $internalRequest->setUserResolver(fn () => $request->user());
                $response = $this->returnDispatch($internalRequest, $business, $warehouse);
                abort_unless($response->getStatusCode() === 201, 422, 'Inspected return could not be restocked.');
                $movement = $response->getData(true)['movement'] ?? null;
            }
            DB::table('warehouse_return_inspections')->where('id', $row->id)->update([
                'status' => $data['decision'] === 'restock' ? 'restocked' : 'rejected',
                'condition' => $data['condition'], 'review_notes' => $data['review_notes'] ?? null,
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
                'return_movement_id' => $movement['id'] ?? null, 'updated_at' => now(),
            ]);
            return ['inspection' => DB::table('warehouse_return_inspections')->where('id', $row->id)->first(), 'movement' => $movement];
        }, attempts: 3);

        return response()->json($result);
    }

    public function returnDispatch(Request $request, Business $business, Warehouse $warehouse): JsonResponse
    {
        abort_unless((int) $warehouse->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'original_dispatch_movement_id' => ['required', 'integer', 'exists:warehouse_movements,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'return_reference' => ['required', 'string', 'max:120', Rule::unique('inventory_dispatch_returns', 'return_reference')->where('business_id', $business->id)],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $result = DB::transaction(function () use ($request, $business, $warehouse, $data): array {
            Warehouse::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($warehouse->id);
            abort_if(WarehouseStockAudit::query()->where('warehouse_id', $warehouse->id)->where('status', 'in_progress')->exists(), 422, 'Warehouse movements are paused while a stock audit is in progress.');

            $original = WarehouseMovement::query()->whereKey($data['original_dispatch_movement_id'])
                ->where('business_id', $business->id)->where('warehouse_id', $warehouse->id)
                ->where('movement_type', 'dispatch')->lockForUpdate()->firstOrFail();
            $product = Product::query()->whereKey($original->product_id)
                ->where('business_id', $business->id)->lockForUpdate()->firstOrFail();
            $quantity = (int) $data['quantity'];
            $productBefore = (int) $product->stock_quantity;
            abort_if($productBefore + $quantity > 4294967295, 422, 'Product stock quantity exceeds the supported limit.');

            if ($original->product_variant_id !== null) {
                $variant = ProductVariant::query()->whereKey($original->product_variant_id)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()->firstOrFail();
                $stock = WarehouseVariantStock::query()->firstOrCreate(
                    ['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'product_variant_id' => $variant->id],
                    ['quantity' => 0]
                );
                $stock = WarehouseVariantStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
                $before = (int) $stock->quantity;
                abort_if($before + $quantity > 4294967295 || (int) $variant->stock_quantity + $quantity > 4294967295, 422, 'Variant stock quantity exceeds the supported limit.');
                $stock->update(['quantity' => $before + $quantity]);
                $variant->update(['stock_quantity' => (int) $variant->stock_quantity + $quantity]);
            } else {
                $variant = null;
                $stock = WarehouseStock::query()->firstOrCreate(
                    ['warehouse_id' => $warehouse->id, 'product_id' => $product->id],
                    ['quantity' => 0]
                );
                $stock = WarehouseStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
                $before = (int) $stock->quantity;
                abort_if($before + $quantity > 4294967295, 422, 'Warehouse stock quantity exceeds the supported limit.');
                $stock->update(['quantity' => $before + $quantity]);
            }

            $product->update(['stock_quantity' => $productBefore + $quantity]);
            $movement = WarehouseMovement::query()->create([
                'business_id' => $business->id,
                'warehouse_id' => $warehouse->id,
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'user_id' => $request->user()->id,
                'movement_type' => 'customer_return',
                'quantity_change' => $quantity,
                'quantity_before' => $before,
                'quantity_after' => $before + $quantity,
                'reference' => $data['return_reference'],
                'notes' => trim(($data['notes'] ?? '').' | Original dispatch movement: '.$original->id) ?: null,
            ]);
            InventoryMovement::query()->create([
                'business_id' => $business->id,
                'product_id' => $product->id,
                'user_id' => $request->user()->id,
                'movement_type' => 'customer_return',
                'quantity_change' => $quantity,
                'quantity_before' => $productBefore,
                'quantity_after' => $productBefore + $quantity,
                'reason' => 'Customer return '.$data['return_reference'].' against dispatch '.$original->id,
            ]);

            $costing = app(InventoryDispatchReturnService::class)->restore(
                $movement,
                (int) $original->id,
                $quantity,
                $data['return_reference'],
                $request->user()->id
            );
            $movement->update(['notes' => trim(($movement->notes ?? '').' | FIFO COGS reversal: '.json_encode($costing))]);

            return [
                'movement' => $movement->fresh()->load(['product:id,name,sku', 'variant:id,name,sku']),
                'product' => $product->fresh(),
                'costing' => $costing,
            ];
        }, attempts: 3);

        return response()->json($result, 201);
    }

    public function move(Request $request, Business $business, Warehouse $warehouse, Product $product): JsonResponse
    {
        abort_unless((int) $warehouse->business_id === (int) $business->id, 404);
        abort_unless((int) $product->business_id === (int) $business->id, 404);
        abort_if(WarehouseStockAudit::query()->where('warehouse_id', $warehouse->id)->where('status', 'in_progress')->exists(), 422, 'Warehouse movements are paused while a stock audit is in progress.');

        $data = $request->validate([
            'movement_type' => ['required', Rule::in(['receive', 'dispatch'])],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'batch_number' => ['nullable', 'string', 'max:100', 'required_if:movement_type,receive', Rule::unique('warehouse_stock_batches', 'batch_number')->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:today', 'required_with:batch_number'],
        ]);

        $result = DB::transaction(function () use ($request, $business, $warehouse, $product, $data): array {
            Warehouse::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($warehouse->id);
            if (WarehouseStockAudit::query()->where('warehouse_id', $warehouse->id)->where('status', 'in_progress')->exists()) {
                abort(422, 'Warehouse movements are paused while a stock audit is in progress.');
            }
            $lockedProduct = Product::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($product->id);
            $stock = WarehouseStock::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'product_id' => $lockedProduct->id],
                ['quantity' => 0]
            );
            $stock = WarehouseStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();

            $before = (int) $stock->quantity;
            $quantity = (int) $data['quantity'];
            $change = $data['movement_type'] === 'receive' ? $quantity : -$quantity;
            $after = $before + $change;
            $productBefore = (int) $lockedProduct->stock_quantity;
            $productAfter = $productBefore + $change;

            if ($after < 0 || $productAfter < 0) {
                abort(422, 'Insufficient available stock for dispatch.');
            }
            if ($after > 4294967295 || $productAfter > 4294967295) {
                abort(422, 'Stock quantity exceeds the supported limit.');
            }

            $batchAllocations = [];
            if ($data['movement_type'] === 'receive') {
                WarehouseStockBatch::query()->create([
                    'business_id' => $business->id,
                    'warehouse_id' => $warehouse->id,
                    'product_id' => $lockedProduct->id,
                    'batch_number' => $data['batch_number'],
                    'expiry_date' => $data['expiry_date'] ?? null,
                    'quantity_received' => $quantity,
                    'quantity_remaining' => $quantity,
                    'received_at' => now(),
                ]);
            } else {
                $remaining = $quantity;
                $batches = WarehouseStockBatch::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->where('product_id', $lockedProduct->id)
                    ->where('quantity_remaining', '>', 0)
                    ->where(fn ($query) => $query->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', now()->toDateString()))
                    ->orderByRaw('expiry_date IS NULL')
                    ->orderBy('expiry_date')
                    ->orderBy('received_at')
                    ->lockForUpdate()->get();
                $trackedBatchQuantity = (int) $batches->sum('quantity_remaining');
                $legacyQuantity = max(0, $before - $trackedBatchQuantity);
                foreach ($batches as $batch) {
                    if ($remaining === 0) {
                        break;
                    }
                    $take = min($remaining, (int) $batch->quantity_remaining);
                    $batch->decrement('quantity_remaining', $take);
                    $batchAllocations[] = ['batch_number' => $batch->batch_number, 'quantity' => $take];
                    $remaining -= $take;
                }
                // Any remaining quantity is legacy stock received before batch tracking existed.
                if ($remaining > $legacyQuantity) {
                    abort(422, 'Insufficient batch and legacy stock for dispatch.');
                }
                if ($remaining > 0) {
                    $batchAllocations[] = ['batch_number' => 'LEGACY-UNTRACKED', 'quantity' => $remaining];
                }
            }

            $stock->update(['quantity' => $after]);
            $lockedProduct->update(['stock_quantity' => $productAfter]);
            $movement = WarehouseMovement::query()->create([
                'business_id' => $business->id,
                'warehouse_id' => $warehouse->id,
                'product_id' => $lockedProduct->id,
                'user_id' => $request->user()->id,
                'movement_type' => $data['movement_type'],
                'quantity_change' => $change,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'reference' => $data['reference'] ?? null,
                'notes' => trim(($data['notes'] ?? '').($batchAllocations ? ' | Batch allocation: '.json_encode($batchAllocations) : '')) ?: null,
            ]);

            $costing = $data['movement_type'] === 'dispatch'
                ? app(InventoryDispatchCostingService::class)->consume($movement, $quantity)
                : null;
            if ($costing !== null) {
                $movement->update(['notes' => trim(($movement->notes ?? '').' | FIFO costing: '.json_encode($costing))]);
            }

            $warehouseStock = $stock->fresh()->load('product:id,name,sku,stock_quantity');
            $warehouseStock->setRelation('batches', WarehouseStockBatch::query()
                ->where('warehouse_id', $stock->warehouse_id)
                ->where('product_id', $stock->product_id)
                ->orderByRaw('expiry_date IS NULL')
                ->orderBy('expiry_date')
                ->orderBy('received_at')
                ->get());

            return [
                'warehouse_stock' => $warehouseStock,
                'product' => $lockedProduct->fresh(),
                'movement' => $movement,
                'batch_allocations' => $batchAllocations,
                'costing' => $costing,
            ];
        });

        return response()->json($result);
    }
    public function moveVariant(
        Request $request,
        Business $business,
        Warehouse $warehouse,
        Product $product,
        ProductVariant $variant
    ): JsonResponse {
        abort_unless((int) $warehouse->business_id === (int) $business->id, 404);
        abort_unless((int) $product->business_id === (int) $business->id, 404);
        abort_unless((int) $variant->product_id === (int) $product->id && $variant->is_active, 404);
        abort_if(WarehouseStockAudit::query()->where('warehouse_id', $warehouse->id)->where('status', 'in_progress')->exists(), 422, 'Warehouse movements are paused while a stock audit is in progress.');

        $data = $request->validate([
            'movement_type' => ['required', Rule::in(['receive', 'dispatch'])],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'batch_number' => ['nullable', 'string', 'max:100', 'required_if:movement_type,receive', Rule::unique('warehouse_stock_batches', 'batch_number')->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:today', 'required_with:batch_number'],
        ]);

        $result = DB::transaction(function () use ($request, $business, $warehouse, $product, $variant, $data): array {
            Warehouse::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($warehouse->id);
            if (WarehouseStockAudit::query()->where('warehouse_id', $warehouse->id)->where('status', 'in_progress')->exists()) {
                abort(422, 'Warehouse movements are paused while a stock audit is in progress.');
            }
            $lockedProduct = Product::query()->where('business_id', $business->id)
                ->lockForUpdate()->findOrFail($product->id);
            $lockedVariant = ProductVariant::query()->where('product_id', $lockedProduct->id)
                ->where('is_active', true)->lockForUpdate()->findOrFail($variant->id);

            $stock = WarehouseVariantStock::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'product_variant_id' => $lockedVariant->id],
                ['product_id' => $lockedProduct->id, 'quantity' => 0]
            );
            $stock = WarehouseVariantStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();

            $before = (int) $stock->quantity;
            $quantity = (int) $data['quantity'];
            $change = $data['movement_type'] === 'receive' ? $quantity : -$quantity;
            $after = $before + $change;
            $variantAfter = (int) $lockedVariant->stock_quantity + $change;
            $productAfter = (int) $lockedProduct->stock_quantity + $change;

            if ($after < 0 || $variantAfter < 0 || $productAfter < 0) {
                abort(422, 'Insufficient available stock for variant dispatch.');
            }
            if ($after > 4294967295 || $variantAfter > 4294967295 || $productAfter > 4294967295) {
                abort(422, 'Variant stock quantity exceeds the supported limit.');
            }

            $batchAllocations = [];
            if ($data['movement_type'] === 'receive') {
                WarehouseStockBatch::query()->create([
                    'business_id' => $business->id,
                    'warehouse_id' => $warehouse->id,
                    'product_id' => $lockedProduct->id,
                    'product_variant_id' => $lockedVariant->id,
                    'batch_number' => $data['batch_number'],
                    'expiry_date' => $data['expiry_date'] ?? null,
                    'quantity_received' => $quantity,
                    'quantity_remaining' => $quantity,
                    'received_at' => now(),
                ]);
                $batchAllocations[] = ['batch_number' => $data['batch_number'], 'quantity' => $quantity];
            } else {
                $remaining = $quantity;
                $batches = WarehouseStockBatch::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->where('product_variant_id', $lockedVariant->id)
                    ->where('quantity_remaining', '>', 0)
                    ->where(fn ($query) => $query->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', now()->toDateString()))
                    ->orderByRaw('expiry_date IS NULL')
                    ->orderBy('expiry_date')
                    ->orderBy('received_at')
                    ->lockForUpdate()->get();
                $trackedBatchQuantity = (int) $batches->sum('quantity_remaining');
                $legacyQuantity = max(0, $before - $trackedBatchQuantity);
                foreach ($batches as $batch) {
                    if ($remaining === 0) {
                        break;
                    }
                    $take = min($remaining, (int) $batch->quantity_remaining);
                    $batch->decrement('quantity_remaining', $take);
                    $batchAllocations[] = ['batch_number' => $batch->batch_number, 'quantity' => $take];
                    $remaining -= $take;
                }
                if ($remaining > $legacyQuantity) {
                    abort(422, 'Insufficient variant batch and legacy stock for dispatch.');
                }
                if ($remaining > 0) {
                    $batchAllocations[] = ['batch_number' => 'LEGACY-UNTRACKED', 'quantity' => $remaining];
                }
            }

            $stock->update(['quantity' => $after]);
            $lockedVariant->update(['stock_quantity' => $variantAfter]);
            $lockedProduct->update(['stock_quantity' => $productAfter]);

            $movement = WarehouseMovement::query()->create([
                'business_id' => $business->id,
                'warehouse_id' => $warehouse->id,
                'product_id' => $lockedProduct->id,
                'product_variant_id' => $lockedVariant->id,
                'user_id' => $request->user()->id,
                'movement_type' => $data['movement_type'],
                'quantity_change' => $change,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'reference' => $data['reference'] ?? null,
                'notes' => trim(($data['notes'] ?? '').($batchAllocations ? ' | Batch allocation: '.json_encode($batchAllocations) : '')) ?: null,
            ]);

            $costing = $data['movement_type'] === 'dispatch'
                ? app(InventoryDispatchCostingService::class)->consume($movement, $quantity)
                : null;
            if ($costing !== null) {
                $movement->update(['notes' => trim(($movement->notes ?? '').' | FIFO costing: '.json_encode($costing))]);
            }

            return [
                'warehouse_variant_stock' => $stock->fresh()->load(['product:id,name,sku,stock_quantity', 'variant:id,name,sku,stock_quantity']),
                'batches' => WarehouseStockBatch::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $lockedVariant->id)->orderByRaw('expiry_date IS NULL')->orderBy('expiry_date')->orderBy('received_at')->get(),
                'batch_allocations' => $batchAllocations,
                'product' => $lockedProduct->fresh(),
                'variant' => $lockedVariant->fresh(),
                'movement' => $movement->load('variant:id,name,sku'),
                'costing' => $costing,
            ];
        });

        return response()->json($result);
    }

}

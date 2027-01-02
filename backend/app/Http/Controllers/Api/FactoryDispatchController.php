<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\FactoryDispatch;
use App\Models\FactoryDispatchEvent;
use App\Models\FactoryProductionBatch;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockBatch;
use App\Models\User;
use App\Notifications\EcosystemNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;

class FactoryDispatchController extends Controller
{
    public function index(Request $request, Business $business): JsonResponse
    {
        $query = FactoryDispatch::query()->where('business_id', $business->id)
            ->with(['batch:id,batch_code,work_order_id', 'batch.workOrder:id,work_order_number,product_id', 'batch.workOrder.product:id,name,sku', 'warehouse:id,name,code', 'events']);
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        return response()->json([
            'dispatches' => $query->latest()->paginate(min(max((int) $request->query('per_page', 30), 1), 100)),
            'summary' => [
                'packed' => (clone $query)->where('status', 'packed')->count(),
                'shipped' => (clone $query)->where('status', 'shipped')->count(),
                'in_transit' => (clone $query)->where('status', 'in_transit')->count(),
                'delivered' => (clone $query)->where('status', 'delivered')->count(),
            ],
        ]);
    }

    public function analytics(Request $request, Business $business): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $from = $filters['from'] ?? now()->subDays(29)->toDateString();
        $to = $filters['to'] ?? today()->toDateString();
        abort_if($to < $from, 422, 'Analytics end date must be on or after the start date.');
        abort_if(now()->parse($from)->diffInDays(now()->parse($to)) > 364, 422, 'Analytics date range cannot exceed 365 days.');

        $rows = FactoryDispatch::query()->where('business_id', $business->id)
            ->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)
            ->with(['events:id,dispatch_id,status,occurred_at', 'batch:id,batch_code'])
            ->orderBy('created_at')->get();

        $statusCounts = $rows->countBy('status');
        $delivered = $rows->where('status', 'delivered');
        $transitHours = $delivered->filter(fn (FactoryDispatch $dispatch): bool => $dispatch->shipped_at && $dispatch->delivered_at)
            ->map(fn (FactoryDispatch $dispatch): float => $dispatch->shipped_at->diffInMinutes($dispatch->delivered_at) / 60);
        $byCarrier = $rows->groupBy('carrier')->map(fn ($items, $carrier): array => [
            'carrier' => $carrier,
            'dispatches' => $items->count(),
            'units' => (int) $items->sum('quantity'),
            'delivered' => $items->where('status', 'delivered')->count(),
            'in_transit' => $items->whereIn('status', ['shipped', 'in_transit'])->count(),
        ])->values();
        $byCountry = $rows->groupBy('destination_country')->map(fn ($items, $country): array => [
            'country' => $country,
            'dispatches' => $items->count(),
            'units' => (int) $items->sum('quantity'),
        ])->values();
        $monthly = $rows->groupBy(fn (FactoryDispatch $dispatch): string => $dispatch->created_at->format('Y-m'))
            ->map(fn ($items, $month): array => [
                'month' => $month,
                'dispatches' => $items->count(),
                'units' => (int) $items->sum('quantity'),
                'delivered' => $items->where('status', 'delivered')->count(),
            ])->values();

        return response()->json([
            'period' => ['from' => $from, 'to' => $to],
            'summary' => [
                'dispatches' => $rows->count(),
                'units_dispatched' => (int) $rows->sum('quantity'),
                'packed' => (int) ($statusCounts['packed'] ?? 0),
                'shipped' => (int) ($statusCounts['shipped'] ?? 0),
                'in_transit' => (int) ($statusCounts['in_transit'] ?? 0),
                'delivered' => (int) ($statusCounts['delivered'] ?? 0),
                'delivery_completion_rate' => $rows->isEmpty() ? null : round($delivered->count() / $rows->count() * 100, 1),
                'average_transit_hours' => $transitHours->isEmpty() ? null : round($transitHours->avg(), 1),
            ],
            'carriers' => $byCarrier,
            'destination_countries' => $byCountry,
            'monthly_dispatches' => $monthly,
        ]);
    }

    public function show(Business $business, FactoryDispatch $dispatch): JsonResponse
    {
        abort_unless((int) $dispatch->business_id === (int) $business->id, 404);
        return response()->json($dispatch->load([
            'batch.workOrder.product:id,name,sku',
            'batch.certificate',
            'warehouse:id,name,code,address,city',
            'creator:id,name',
            'events.recorder:id,name',
        ]));
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'batch_id' => ['required', 'integer', Rule::exists('factory_production_batches', 'id')->where('business_id', $business->id)],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'dispatch_number' => ['required', 'string', 'max:80', Rule::unique('factory_dispatches', 'dispatch_number')->where('business_id', $business->id)],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'carrier' => ['required', 'string', 'max:120'],
            'tracking_number' => ['nullable', 'string', 'max:120', Rule::unique('factory_dispatches', 'tracking_number')->where('business_id', $business->id)],
            'destination_name' => ['required', 'string', 'max:160'],
            'destination_address' => ['required', 'string', 'max:2000'],
            'destination_country' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $dispatch = DB::transaction(function () use ($request, $business, $data): FactoryDispatch {
            $batch = FactoryProductionBatch::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($data['batch_id']);
            abort_unless($batch->status === 'released' && $batch->certificate()->exists(), 422, 'Only released batches with a quality certificate can be dispatched.');
            $warehouse = Warehouse::query()->where('business_id', $business->id)->where('is_active', true)->lockForUpdate()->findOrFail($data['warehouse_id']);
            abort_if(DB::table('warehouse_stock_audits')->where('warehouse_id', $warehouse->id)->where('status', 'in_progress')->exists(), 422, 'Dispatch is paused while a warehouse stock audit is in progress.');

            $alreadyDispatched = (int) FactoryDispatch::query()->where('batch_id', $batch->id)->sum('quantity');
            abort_if($alreadyDispatched + (int) $data['quantity'] > (int) $batch->quantity, 422, 'Dispatch quantity exceeds the remaining certified batch quantity.');

            $product = Product::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($batch->workOrder->product_id);
            $stock = WarehouseStock::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->lockForUpdate()->first();
            $quantity = (int) $data['quantity'];
            abort_if(!$stock || (int) $stock->quantity < $quantity, 422, 'Selected warehouse does not have enough finished goods stock.');

            $stockBefore = (int) $stock->quantity;
            $productBefore = (int) $product->stock_quantity;
            abort_if($productBefore < $quantity, 422, 'Business product stock is lower than the requested dispatch quantity.');

            $remaining = $quantity;
            $stockBatches = WarehouseStockBatch::query()->where('warehouse_id', $warehouse->id)
                ->where('product_id', $product->id)->where('quantity_remaining', '>', 0)
                ->orderByRaw('expiry_date IS NULL')->orderBy('expiry_date')->orderBy('received_at')
                ->lockForUpdate()->get();
            foreach ($stockBatches as $stockBatch) {
                if ($remaining <= 0) break;
                $take = min($remaining, (int) $stockBatch->quantity_remaining);
                $stockBatch->decrement('quantity_remaining', $take);
                $remaining -= $take;
            }
            abort_if($remaining > 0, 422, 'Warehouse batch-level stock is insufficient to fulfil this dispatch.');

            $stock->update(['quantity' => $stockBefore - $quantity]);
            $product->update(['stock_quantity' => $productBefore - $quantity]);
            $dispatch = FactoryDispatch::query()->create([
                ...$data,
                'business_id' => $business->id,
                'public_tracking_code' => (string) Str::uuid(),
                'status' => 'packed',
                'created_by' => $request->user()->id,
            ]);
            WarehouseMovement::query()->create([
                'business_id' => $business->id, 'warehouse_id' => $warehouse->id,
                'product_id' => $product->id, 'user_id' => $request->user()->id,
                'movement_type' => 'dispatch', 'quantity_change' => -$quantity,
                'quantity_before' => $stockBefore, 'quantity_after' => $stockBefore - $quantity,
                'reference' => $data['dispatch_number'],
                'notes' => 'Finished goods packed for dispatch '.$batch->batch_code,
            ]);
            FactoryDispatchEvent::query()->create([
                'dispatch_id' => $dispatch->id, 'business_id' => $business->id,
                'recorded_by' => $request->user()->id, 'status' => 'packed',
                'location' => $warehouse->name, 'notes' => 'Goods packed and warehouse stock allocated.',
                'occurred_at' => now(),
            ]);
            return $dispatch->load(['batch.workOrder.product:id,name,sku', 'warehouse:id,name,code', 'events']);
        }, attempts: 3);

        return response()->json($dispatch, 201);
    }

    public function publicTrack(string $trackingCode): JsonResponse
    {
        $dispatch = FactoryDispatch::query()
            ->where('public_tracking_code', $trackingCode)
            ->with(['events' => fn ($query) => $query->select(['id', 'dispatch_id', 'status', 'location', 'occurred_at'])->orderBy('occurred_at')])
            ->firstOrFail();

        return response()->json([
            'dispatch_number' => $dispatch->dispatch_number,
            'carrier' => $dispatch->carrier,
            'carrier_tracking_number' => $dispatch->tracking_number,
            'destination_country' => $dispatch->destination_country,
            'status' => $dispatch->status,
            'shipped_at' => $dispatch->shipped_at,
            'delivered_at' => $dispatch->delivered_at,
            'events' => $dispatch->events->map(fn (FactoryDispatchEvent $event): array => [
                'status' => $event->status,
                'location' => $event->location,
                'occurred_at' => $event->occurred_at,
            ])->values(),
        ]);
    }

    public function updateStatus(Request $request, Business $business, FactoryDispatch $dispatch): JsonResponse
    {
        abort_unless((int) $dispatch->business_id === (int) $business->id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['shipped', 'in_transit', 'delivered'])],
            'location' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        $updated = DB::transaction(function () use ($request, $business, $dispatch, $data): FactoryDispatch {
            $locked = FactoryDispatch::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($dispatch->id);
            $allowed = ['packed' => 'shipped', 'shipped' => 'in_transit', 'in_transit' => 'delivered'];
            abort_unless(($allowed[$locked->status] ?? null) === $data['status'], 422, 'Dispatch status must follow packed → shipped → in transit → delivered.');
            $occurredAt = $data['occurred_at'] ?? now();
            $changes = ['status' => $data['status']];
            if ($data['status'] === 'shipped') $changes['shipped_at'] = $occurredAt;
            if ($data['status'] === 'delivered') $changes['delivered_at'] = $occurredAt;
            $locked->update($changes);
            FactoryDispatchEvent::query()->create([
                'dispatch_id' => $locked->id, 'business_id' => $business->id,
                'recorded_by' => $request->user()->id, 'status' => $data['status'],
                'location' => $data['location'] ?? null, 'notes' => $data['notes'] ?? null,
                'occurred_at' => $occurredAt,
            ]);
            return $locked->fresh(['batch.workOrder.product:id,name,sku', 'warehouse:id,name,code', 'events']);
        });

        User::find($updated->created_by)?->notify(new EcosystemNotification(
            'Factory dispatch status updated',
            'Dispatch '.$updated->dispatch_number.' status changed to '.$updated->status.'.'.(! empty($data['location']) ? ' Location: '.$data['location'].'.' : '').(! empty($data['notes']) ? ' '.$data['notes'] : ''),
            '/factory/dispatches',
            'factory_dispatch',
            ['dispatch_id' => $updated->id, 'status' => $updated->status],
        ));

        return response()->json($updated);
    }
}
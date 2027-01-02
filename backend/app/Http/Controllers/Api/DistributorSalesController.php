<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\DistributorRetailer;
use App\Models\DistributorRetailerCreditEntry;
use App\Models\DistributorSalesOrder;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use App\Models\WarehouseStock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DistributorSalesController extends Controller
{
    private function ensureDistributor(Business $business): void
    {
        abort_unless($business->business_type === 'distributor', 404);
    }

    public function index(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $orders = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)
            ->with(['retailerLink.retailer:id,name,slug', 'warehouse:id,name,code', 'items.product:id,name,sku'])
            ->latest()->paginate(min((int) $request->query('per_page', 20), 50));
        $allocatedByOrder = DB::table('distributor_retailer_payment_allocations')
            ->whereIn('sales_order_id', $orders->getCollection()->pluck('id'))
            ->select('sales_order_id')
            ->selectRaw('COALESCE(SUM(amount_minor), 0) as paid_minor')
            ->groupBy('sales_order_id')
            ->pluck('paid_minor', 'sales_order_id');
        $orders->getCollection()->transform(function (DistributorSalesOrder $order) use ($allocatedByOrder): DistributorSalesOrder {
            $paid = (int) ($allocatedByOrder->get($order->id) ?? 0);
            $order->setAttribute('paid_minor', $paid);
            $order->setAttribute('outstanding_minor', max(0, (int) $order->total_minor - $paid));
            return $order;
        });

        $retailers = DistributorRetailer::query()->where('distributor_business_id', $business->id)
            ->where('status', 'active')->with('retailer:id,name,slug')->orderBy('id')->get();

        return response()->json([
            'orders' => $orders,
            'retailers' => $retailers,
            'warehouses' => Warehouse::query()->where('business_id', $business->id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'products' => Product::query()->where('business_id', $business->id)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'sku', 'currency_code', 'price', 'stock_quantity']),
            'summary' => [
                'orders' => DistributorSalesOrder::query()->where('distributor_business_id', $business->id)->count(),
                'draft' => DistributorSalesOrder::query()->where('distributor_business_id', $business->id)->where('status', 'draft')->count(),
                'approved' => DistributorSalesOrder::query()->where('distributor_business_id', $business->id)->where('status', 'approved')->count(),
                'dispatched' => DistributorSalesOrder::query()->where('distributor_business_id', $business->id)->where('status', 'dispatched')->count(),
            ],
        ]);
    }


    public function retailerPerformance(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'currency_code' => ['required', 'string', 'size:3'],
        ]);

        $rows = DistributorRetailer::query()
            ->join('businesses as retailer_businesses', 'retailer_businesses.id', '=', 'distributor_retailers.retailer_business_id')
            ->leftJoin('distributor_sales_orders as sales_orders', function ($join) use ($filters): void {
                $join->on('sales_orders.retailer_link_id', '=', 'distributor_retailers.id')
                    ->where('sales_orders.status', '=', 'dispatched');
                if (!empty($filters['from'])) {
                    $join->where('sales_orders.dispatched_at', '>=', $filters['from'].' 00:00:00');
                }
                if (!empty($filters['to'])) {
                    $join->where('sales_orders.dispatched_at', '<=', $filters['to'].' 23:59:59');
                }
                if (!empty($filters['currency_code'])) {
                    $join->where('sales_orders.currency_code', '=', strtoupper($filters['currency_code']));
                }
            })
            ->where('distributor_retailers.distributor_business_id', $business->id)
            ->select([
                'distributor_retailers.id as retailer_link_id',
                'retailer_businesses.name as retailer_name',
                'distributor_retailers.status as retailer_status',
                'distributor_retailers.credit_currency',
                'distributor_retailers.credit_limit_minor',
                'distributor_retailers.credit_used_minor',
                'distributor_retailers.credit_reserved_minor',
                'distributor_retailers.payment_terms',
            ])
            ->selectRaw('COUNT(sales_orders.id) as dispatched_orders')
            ->selectRaw('COALESCE(SUM(sales_orders.total_minor), 0) as sales_revenue_minor')
            ->selectRaw('MAX(sales_orders.dispatched_at) as last_dispatch_at')
            ->groupBy(
                'distributor_retailers.id',
                'retailer_businesses.name',
                'distributor_retailers.status',
                'distributor_retailers.credit_currency',
                'distributor_retailers.credit_limit_minor',
                'distributor_retailers.credit_used_minor',
                'distributor_retailers.credit_reserved_minor',
                'distributor_retailers.payment_terms'
            )
            ->orderByDesc('sales_revenue_minor')
            ->get()
            ->map(fn ($row): array => [
                'retailer_link_id' => (int) $row->retailer_link_id,
                'retailer_name' => $row->retailer_name,
                'retailer_status' => $row->retailer_status,
                'currency_code' => strtoupper($filters['currency_code']),
                'credit_currency' => strtoupper($row->credit_currency),
                'dispatched_orders' => (int) $row->dispatched_orders,
                'sales_revenue_minor' => (int) $row->sales_revenue_minor,
                'credit_limit_minor' => (int) $row->credit_limit_minor,
                'credit_used_minor' => (int) $row->credit_used_minor,
                'credit_reserved_minor' => (int) $row->credit_reserved_minor,
                'credit_available_minor' => max(0, (int) $row->credit_limit_minor - (int) $row->credit_used_minor - (int) $row->credit_reserved_minor),
                'payment_terms' => $row->payment_terms,
                'last_dispatch_at' => $row->last_dispatch_at,
            ]);

        return response()->json([
            'retailers' => $rows,
            'summary' => [
                'retailers' => $rows->count(),
                'credit_by_currency' => DistributorRetailer::query()
                    ->where('distributor_business_id', $business->id)
                    ->select('credit_currency')
                    ->selectRaw('COALESCE(SUM(credit_used_minor), 0) as outstanding_credit_minor')
                    ->selectRaw('COALESCE(SUM(credit_reserved_minor), 0) as reserved_credit_minor')
                    ->selectRaw('COALESCE(SUM(CASE WHEN credit_limit_minor - credit_used_minor - credit_reserved_minor > 0 THEN credit_limit_minor - credit_used_minor - credit_reserved_minor ELSE 0 END), 0) as available_credit_minor')
                    ->groupBy('credit_currency')
                    ->get(),
            ],
            'filters' => [
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
                'currency_code' => isset($filters['currency_code']) ? strtoupper($filters['currency_code']) : null,
            ],
        ]);
    }


    public function financialSummary(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $sales = DistributorSalesOrder::query()
            ->where('distributor_business_id', $business->id)
            ->where('status', 'dispatched')
            ->when($filters['from'] ?? null, fn ($q, $date) => $q->where('dispatched_at', '>=', $date.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $date) => $q->where('dispatched_at', '<=', $date.' 23:59:59'))
            ->select('currency_code')
            ->selectRaw('COUNT(*) as dispatched_orders')
            ->selectRaw('COALESCE(SUM(total_minor), 0) as gross_sales_minor')
            ->groupBy('currency_code')
            ->get();

        $receipts = DB::table('distributor_sales_order_payments as payments')
            ->join('distributor_sales_orders as sales_orders', 'sales_orders.id', '=', 'payments.sales_order_id')
            ->where('sales_orders.distributor_business_id', $business->id)
            ->where('sales_orders.status', 'dispatched')
            ->when($filters['from'] ?? null, fn ($q, $date) => $q->where('sales_orders.dispatched_at', '>=', $date.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $date) => $q->where('sales_orders.dispatched_at', '<=', $date.' 23:59:59'))
            ->select('sales_orders.currency_code')
            ->selectRaw('COALESCE(SUM(payments.amount_minor), 0) as manually_confirmed_prepaid_minor')
            ->groupBy('sales_orders.currency_code')
            ->get()
            ->keyBy('currency_code');

        $credit = DistributorRetailer::query()
            ->where('distributor_business_id', $business->id)
            ->select('credit_currency')
            ->selectRaw('COALESCE(SUM(credit_limit_minor), 0) as credit_limit_minor')
            ->selectRaw('COALESCE(SUM(credit_used_minor), 0) as outstanding_credit_minor')
            ->selectRaw('COALESCE(SUM(credit_reserved_minor), 0) as reserved_credit_minor')
            ->selectRaw('COALESCE(SUM(CASE WHEN credit_limit_minor - credit_used_minor - credit_reserved_minor > 0 THEN credit_limit_minor - credit_used_minor - credit_reserved_minor ELSE 0 END), 0) as available_credit_minor')
            ->groupBy('credit_currency')
            ->get();

        return response()->json([
            'sales_by_currency' => $sales->map(fn ($row): array => [
                'currency_code' => strtoupper($row->currency_code),
                'dispatched_orders' => (int) $row->dispatched_orders,
                'gross_sales_minor' => (int) $row->gross_sales_minor,
                'manually_confirmed_prepaid_minor' => (int) ($receipts->get($row->currency_code)?->manually_confirmed_prepaid_minor ?? 0),
            ])->values(),
            'credit_by_currency' => $credit->map(fn ($row): array => [
                'currency_code' => strtoupper($row->credit_currency),
                'credit_limit_minor' => (int) $row->credit_limit_minor,
                'outstanding_credit_minor' => (int) $row->outstanding_credit_minor,
                'reserved_credit_minor' => (int) $row->reserved_credit_minor,
                'available_credit_minor' => (int) $row->available_credit_minor,
            ])->values(),
            'filters' => ['from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null],
            'definitions' => [
                'gross_sales' => 'Total value of dispatched wholesale orders, before costs and expenses.',
                'prepaid_receipts' => 'Manual prepayment confirmations recorded for dispatched orders; not independently verified bank settlements.',
                'outstanding_credit' => 'Current retailer credit used balance; not a profit or cash collection figure.',
            ],
        ]);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $data = $request->validate([
            'retailer_link_id' => ['required', 'integer', Rule::exists('distributor_retailers', 'id')->where('distributor_business_id', $business->id)->where('status', 'active')],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('business_id', $business->id)->where('is_active', true)],
            'payment_type' => ['required', Rule::in(['prepaid', 'credit'])],
            'currency_code' => ['required', 'string', 'size:3'],
            'retailer_note' => ['nullable', 'string', 'max:2000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('business_id', $business->id)->where('status', 'active')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_price_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ]);

        $order = DB::transaction(function () use ($request, $business, $data): DistributorSalesOrder {
            $retailer = DistributorRetailer::query()->where('distributor_business_id', $business->id)
                ->lockForUpdate()->findOrFail($data['retailer_link_id']);
            abort_unless($retailer->status === 'active', 422, 'Retailer must be active before placing a wholesale order.');

            $warehouse = Warehouse::query()->where('business_id', $business->id)
                ->where('is_active', true)->findOrFail($data['warehouse_id']);
            $products = Product::query()->where('business_id', $business->id)
                ->whereIn('id', collect($data['items'])->pluck('product_id'))->get()->keyBy('id');
            abort_unless($products->count() === count($data['items']), 422, 'One or more products are outside this distributor catalogue.');

            $subtotal = 0;
            $lines = [];
            foreach ($data['items'] as $line) {
                $product = $products->get($line['product_id']);
                abort_unless(strtoupper($product->currency_code) === strtoupper($data['currency_code']), 422, 'All products and order must use the same currency.');
                $total = (int) $line['quantity'] * (int) $line['unit_price_minor'];
                abort_if($total > 999999999999 || $subtotal > 999999999999 - $total, 422, 'Wholesale order total exceeds the supported limit.');
                $subtotal += $total;
                $lines[] = [
                    'product_id' => $product->id, 'product_name' => $product->name,
                    'sku' => $product->sku, 'quantity' => $line['quantity'],
                    'unit_price_minor' => $line['unit_price_minor'], 'line_total_minor' => $total,
                ];
            }

            if ($data['payment_type'] === 'credit') {
                abort_unless($retailer->payment_terms !== 'prepaid', 422, 'Retailer is not approved for credit terms.');
                abort_unless($retailer->credit_currency === strtoupper($data['currency_code']), 422, 'Order currency does not match the retailer credit facility.');
                $available = (int) $retailer->credit_limit_minor - (int) $retailer->credit_used_minor - (int) $retailer->credit_reserved_minor;
                abort_if($subtotal > $available, 422, 'Retailer credit limit exceeded. Available credit: '.max(0, $available).' minor units.');
                $retailer->increment('credit_reserved_minor', $subtotal);
            }

            $order = DistributorSalesOrder::query()->create([
                'distributor_business_id' => $business->id,
                'retailer_link_id' => $retailer->id,
                'warehouse_id' => $warehouse->id,
                'order_number' => 'DSO-'.now()->format('ymd').'-'.strtoupper(bin2hex(random_bytes(4))),
                'currency_code' => strtoupper($data['currency_code']),
                'payment_type' => $data['payment_type'],
                'status' => 'draft',
                'subtotal_minor' => $subtotal,
                'total_minor' => $subtotal,
                'retailer_note' => $data['retailer_note'] ?? null,
                'internal_note' => $data['internal_note'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            $order->items()->createMany($lines);
            return $order->load(['retailerLink.retailer:id,name,slug', 'warehouse:id,name,code', 'items']);
        });

        return response()->json(['order' => $order, 'message' => 'Draft wholesale order created. Stock is checked again at dispatch; no inventory has been moved.'], 201);
    }

    public function approve(Request $request, Business $business, DistributorSalesOrder $order): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $order->distributor_business_id === (int) $business->id, 404);
        $fullyCosted = false;
        $order = DB::transaction(function () use ($request, $business, $order, &$fullyCosted): DistributorSalesOrder {
            $locked = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)->lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->status === 'draft', 409, 'Only draft wholesale orders can be approved.');
            abort_if((int) $locked->created_by === (int) $request->user()->id, 403, 'The order creator cannot approve their own order.');
            abort_unless($locked->retailerLink()->where('status', 'active')->exists(), 422, 'Retailer must remain active.');
            $locked->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
            return $locked->fresh(['retailerLink.retailer:id,name', 'warehouse:id,name', 'items']);
        });
        return response()->json(['order' => $order]);
    }

    public function confirmPrepayment(Request $request, Business $business, DistributorSalesOrder $order): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $order->distributor_business_id === (int) $business->id, 404);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'payment_channel' => ['required', Rule::in(['bank_transfer', 'cash', 'card_pos', 'other'])],
            'payment_reference' => ['required', 'string', 'max:120'],
            'confirmation_note' => ['nullable', 'string', 'max:1500'],
        ]);

        $order = DB::transaction(function () use ($request, $business, $order, $data): DistributorSalesOrder {
            $locked = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)->lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->status === 'approved', 409, 'Only approved orders can have prepayment confirmed.');
            abort_unless($locked->payment_type === 'prepaid', 422, 'Credit orders do not require prepaid confirmation.');
            abort_unless($locked->payment_status === 'unpaid', 409, 'Prepayment has already been confirmed.');
            abort_unless((int) $data['amount_minor'] === (int) $locked->total_minor, 422, 'Confirmed payment amount must exactly match the wholesale order total.');

            DB::table('distributor_sales_order_payments')->insert([
                'sales_order_id' => $locked->id,
                'amount_minor' => $data['amount_minor'],
                'payment_channel' => $data['payment_channel'],
                'payment_reference' => $data['payment_reference'],
                'confirmation_type' => 'manual',
                'confirmation_note' => $data['confirmation_note'] ?? null,
                'confirmed_by' => $request->user()->id,
                'confirmed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $locked->update(['payment_status' => 'manual_confirmed']);
            return $locked->fresh(['retailerLink.retailer:id,name', 'warehouse:id,name', 'items']);
        });

        return response()->json([
            'order' => $order,
            'message' => 'Manual prepayment confirmation recorded. This action does not contact a bank, payment gateway or card network.',
        ]);
    }

    public function dispatch(Request $request, Business $business, DistributorSalesOrder $order): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $order->distributor_business_id === (int) $business->id, 404);

        $fullyCosted = false;
        $order = DB::transaction(function () use ($request, $business, $order, &$fullyCosted): DistributorSalesOrder {
            $locked = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)
                ->lockForUpdate()->with('items')->findOrFail($order->id);
            abort_unless($locked->status === 'approved', 409, 'Only approved orders can be dispatched.');
            abort_unless($locked->payment_type === 'credit' || $locked->payment_status === 'manual_confirmed', 422, 'Prepaid order requires manual payment confirmation before dispatch.');

            $retailer = DistributorRetailer::query()->where('distributor_business_id', $business->id)
                ->lockForUpdate()->findOrFail($locked->retailer_link_id);
            abort_unless($retailer->status === 'active', 422, 'Retailer must remain active before dispatch.');

            if ($locked->payment_type === 'credit') {
                abort_unless((int) $retailer->credit_reserved_minor >= (int) $locked->total_minor, 409, 'Reserved retailer credit is missing.');
                $before = (int) $retailer->credit_used_minor;
                $retailer->decrement('credit_reserved_minor', $locked->total_minor);
                $retailer->increment('credit_used_minor', $locked->total_minor);
                DistributorRetailerCreditEntry::query()->create([
                    'retailer_link_id' => $retailer->id,
                    'sales_order_id' => $locked->id,
                    'entry_type' => 'order_debit',
                    'amount_minor' => $locked->total_minor,
                    'balance_before_minor' => $before,
                    'balance_after_minor' => $before + (int) $locked->total_minor,
                    'currency_code' => $locked->currency_code,
                    'reference' => $locked->order_number,
                    'notes' => 'Credit consumed when wholesale order dispatched.',
                    'created_by' => $request->user()->id,
                ]);
            }

            $warehouse = Warehouse::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($locked->warehouse_id);
            $costLayers = app(\App\Services\Inventory\InventoryCostLayerService::class);
            $fullyCosted = $locked->items->every(fn ($line): bool =>
                $costLayers->availableQuantity((int) $business->id, (int) $warehouse->id, (int) $line->product_id, null, $locked->currency_code) >= (int) $line->quantity
            );
            foreach ($locked->items as $line) {
                $stock = WarehouseStock::query()->where('warehouse_id', $warehouse->id)
                    ->where('product_id', $line->product_id)->lockForUpdate()->first();
                abort_if(!$stock || (int) $stock->quantity < (int) $line->quantity, 422, 'Insufficient warehouse stock for product '.$line->product_name.'.');
                $product = Product::query()->where('business_id', $business->id)->lockForUpdate()->findOrFail($line->product_id);
                abort_if((int) $product->stock_quantity < (int) $line->quantity, 422, 'Product aggregate stock is lower than warehouse stock for '.$line->product_name.'.');

                $before = (int) $stock->quantity;
                $after = $before - (int) $line->quantity;
                $stock->update(['quantity' => $after]);
                $product->decrement('stock_quantity', (int) $line->quantity);
                $movement = WarehouseMovement::query()->create([
                    'business_id' => $business->id, 'warehouse_id' => $warehouse->id,
                    'product_id' => $product->id, 'user_id' => $request->user()->id,
                    'movement_type' => 'dispatch', 'quantity_change' => -(int) $line->quantity,
                    'quantity_before' => $before, 'quantity_after' => $after,
                    'reference' => $locked->order_number, 'notes' => 'Distributor wholesale retailer order dispatch.',
                ]);
                if ($fullyCosted) {
                    $costLayers->consumeForDistributorDispatch(
                        (int) $business->id, (int) $warehouse->id, (int) $product->id,
                        null, (int) $line->quantity, $locked->currency_code, (int) $movement->id
                    );
                }
            }

            $locked->update(['status' => 'dispatched', 'dispatched_by' => $request->user()->id, 'dispatched_at' => now()]);
            return $locked->fresh(['retailerLink.retailer:id,name', 'warehouse:id,name', 'items']);
        });

        return response()->json(['order' => $order, 'costing_status' => $fullyCosted ? 'fifo_cost_posted' : 'missing_or_insufficient_cost_layers', 'message' => $fullyCosted ? 'Wholesale order dispatched. FIFO inventory cost was consumed and COGS journals were posted.' : 'Wholesale order dispatched. One or more lines lack sufficient approved FIFO cost layers in the order currency; this dispatch is not included in costed COGS.']);
    }

    public function cancel(Request $request, Business $business, DistributorSalesOrder $order): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $order->distributor_business_id === (int) $business->id, 404);
        $order = DB::transaction(function () use ($request, $business, $order): DistributorSalesOrder {
            $locked = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)->lockForUpdate()->findOrFail($order->id);
            abort_unless(in_array($locked->status, ['draft', 'approved'], true), 409, 'Only draft or approved orders can be cancelled before dispatch.');
            if ($locked->payment_type === 'credit') {
                $retailer = DistributorRetailer::query()->where('distributor_business_id', $business->id)->lockForUpdate()->findOrFail($locked->retailer_link_id);
                abort_if((int) $retailer->credit_reserved_minor < (int) $locked->total_minor, 409, 'Reserved retailer credit is missing.');
                $retailer->decrement('credit_reserved_minor', $locked->total_minor);
            }
            $locked->update(['status' => 'cancelled', 'internal_note' => trim(($locked->internal_note ? $locked->internal_note."\n" : '').'Cancelled by '.$request->user()->id.' at '.now()->toIso8601String())]);
            return $locked->fresh(['retailerLink.retailer:id,name', 'warehouse:id,name', 'items']);
        });
        return response()->json(['order' => $order, 'message' => 'Order cancelled before dispatch. Reserved retailer credit has been released; no stock was moved.']);
    }



    public function collectRetailerPayment(Request $request, Business $business, DistributorRetailer $retailer): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $retailer->distributor_business_id === (int) $business->id, 404);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'currency_code' => ['required', 'string', 'size:3'],
            'payment_channel' => ['required', Rule::in(['bank_transfer', 'cash', 'card_pos', 'other'])],
            'payment_reference' => ['required', 'string', 'min:3', 'max:120'],
            'received_at' => ['sometimes', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $currency = strtoupper($data['currency_code']);
        $reference = trim($data['payment_reference']);
        abort_if($reference === '', 422, 'Payment reference is required.');

        $result = DB::transaction(function () use ($request, $business, $retailer, $data, $currency, $reference): array {
            $locked = DistributorRetailer::query()
                ->where('distributor_business_id', $business->id)
                ->lockForUpdate()->findOrFail($retailer->id);
            abort_unless($locked->status === 'active', 422, 'Retailer relationship is not active.');
            abort_unless(strtoupper($locked->credit_currency) === $currency, 422, 'Payment currency must match the retailer credit facility.');
            abort_if(DB::table('distributor_retailer_payment_receipts')
                ->where('distributor_business_id', $business->id)
                ->where('payment_reference', $reference)->exists(), 422, 'This payment reference has already been recorded.');
            $amount = (int) $data['amount_minor'];
            $before = (int) $locked->credit_used_minor;
            abort_if($amount > $before, 422, 'Payment exceeds current outstanding retailer credit.');

            $orders = DistributorSalesOrder::query()
                ->where('distributor_business_id', $business->id)
                ->where('retailer_link_id', $locked->id)
                ->where('status', 'dispatched')
                ->where('payment_type', 'credit')
                ->where('currency_code', $currency)
                ->orderBy('dispatched_at')->orderBy('id')
                ->lockForUpdate()->get(['id', 'total_minor', 'order_number']);

            $remaining = $amount;
            $allocations = [];
            foreach ($orders as $order) {
                $alreadyAllocated = (int) DB::table('distributor_retailer_payment_allocations')
                    ->where('sales_order_id', $order->id)->sum('amount_minor');
                $open = max(0, (int) $order->total_minor - $alreadyAllocated);
                if ($open === 0) {
                    continue;
                }
                $allocated = min($remaining, $open);
                $allocations[] = [
                    'sales_order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'amount_minor' => $allocated,
                ];
                $remaining -= $allocated;
                if ($remaining === 0) {
                    break;
                }
            }
            abort_if($remaining > 0, 409, 'Outstanding credit cannot be fully allocated to dispatched credit orders. Review the retailer credit ledger before recording this receipt.');

            $receiptId = DB::table('distributor_retailer_payment_receipts')->insertGetId([
                'distributor_business_id' => $business->id,
                'retailer_link_id' => $locked->id,
                'currency_code' => $currency,
                'amount_minor' => $amount,
                'payment_channel' => $data['payment_channel'],
                'payment_reference' => $reference,
                'received_at' => $data['received_at'] ?? now(),
                'notes' => $data['notes'] ?? null,
                'recorded_by' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($allocations as $allocation) {
                DB::table('distributor_retailer_payment_allocations')->insert([
                    'receipt_id' => $receiptId,
                    'sales_order_id' => $allocation['sales_order_id'],
                    'amount_minor' => $allocation['amount_minor'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $locked->decrement('credit_used_minor', $amount);
            DistributorRetailerCreditEntry::query()->create([
                'retailer_link_id' => $locked->id,
                'sales_order_id' => null,
                'entry_type' => 'payment_credit',
                'amount_minor' => $amount,
                'balance_before_minor' => $before,
                'balance_after_minor' => $before - $amount,
                'currency_code' => $currency,
                'reference' => $reference,
                'notes' => 'Retailer payment receipt allocated to dispatched credit orders. Receipt #'.$receiptId.'.',
                'created_by' => $request->user()->id,
            ]);

            return [
                'receipt' => DB::table('distributor_retailer_payment_receipts')->where('id', $receiptId)->first(),
                'allocations' => $allocations,
                'credit_balance_before_minor' => $before,
                'credit_balance_after_minor' => $before - $amount,
            ];
        });

        return response()->json([
            ...$result,
            'message' => 'Retailer payment recorded and allocated to oldest outstanding dispatched credit orders. This is an operator-recorded receipt, not independent bank verification.',
        ], 201);
    }


    public function retailerPaymentReconciliationQueue(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3'],
        ]);
        $receipts = DB::table('distributor_retailer_payment_receipts as receipts')
            ->join('distributor_retailers as links', 'links.id', '=', 'receipts.retailer_link_id')
            ->leftJoin('businesses as retailers', 'retailers.id', '=', 'links.retailer_business_id')
            ->leftJoin('distributor_retailer_bank_reconciliations as matches', 'matches.receipt_id', '=', 'receipts.id')
            ->where('receipts.distributor_business_id', $business->id)
            ->where('receipts.payment_channel', 'bank_transfer')
            ->whereNull('matches.id')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('receipts.currency_code', strtoupper($v)))
            ->orderBy('receipts.received_at')
            ->get([
                'receipts.id', 'receipts.retailer_link_id', 'retailers.name as retailer_name',
                'receipts.currency_code', 'receipts.amount_minor', 'receipts.payment_reference',
                'receipts.received_at',
            ]);

        $references = $receipts->pluck('payment_reference')->filter()->unique()->values();
        $currencies = $receipts->pluck('currency_code')->filter()->unique()->values();
        $candidateRows = collect();
        if ($references->isNotEmpty()) {
            $candidateRows = DB::table('bank_statement_rows as rows')
                ->join('bank_statement_batches as batches', 'batches.id', '=', 'rows.batch_id')
                ->leftJoin('distributor_retailer_bank_reconciliations as matches', 'matches.bank_statement_row_id', '=', 'rows.id')
                ->whereNull('matches.id')
                ->whereIn('rows.currency_code', $currencies)
                ->where(function ($query) use ($references): void {
                    $query->whereIn('rows.bank_transaction_reference', $references)
                        ->orWhereIn('rows.settlement_reference', $references);
                })
                ->orderByDesc('rows.value_date')
                ->get([
                    'rows.id', 'rows.bank_transaction_reference', 'rows.settlement_reference',
                    'rows.credit_amount_minor', 'rows.currency_code', 'rows.value_date',
                    'batches.bank_name', 'batches.bank_account_ref', 'batches.original_filename',
                ])
                ->filter(function ($row) use ($receipts): bool {
                    return $receipts->contains(fn ($receipt): bool =>
                        strtoupper((string) $receipt->currency_code) === strtoupper((string) $row->currency_code)
                        && (int) $receipt->amount_minor === (int) $row->credit_amount_minor
                        && ((string) $receipt->payment_reference === (string) $row->bank_transaction_reference
                            || (string) $receipt->payment_reference === (string) $row->settlement_reference)
                    );
                })->values();
        }

        return response()->json([
            'receipts' => $receipts,
            'candidate_bank_rows' => $candidateRows,
            'basis' => 'Only imported bank statement credits with an exact receipt-reference candidate are shown. Final matching requires exact reference, amount and currency. Matching records audit evidence only; it does not post cash or change retailer credit a second time.',
        ]);
    }

    public function reconcileRetailerPayment(Request $request, Business $business, int $receipt): JsonResponse
    {
        $this->ensureDistributor($business);
        $data = $request->validate([
            'bank_statement_row_id' => ['required', 'integer', 'min:1'],
        ]);

        $result = DB::transaction(function () use ($request, $business, $receipt, $data): array {
            $payment = DB::table('distributor_retailer_payment_receipts')
                ->where('distributor_business_id', $business->id)
                ->where('id', $receipt)
                ->lockForUpdate()
                ->first();
            abort_unless($payment, 404, 'Retailer payment receipt was not found.');
            abort_unless($payment->payment_channel === 'bank_transfer', 422, 'Only bank-transfer receipts can be matched to bank statement credits.');
            abort_if(DB::table('distributor_retailer_bank_reconciliations')->where('receipt_id', $receipt)->exists(), 409, 'This receipt has already been reconciled.');

            $bankRow = DB::table('bank_statement_rows')->where('id', $data['bank_statement_row_id'])->lockForUpdate()->first();
            abort_unless($bankRow, 404, 'Imported bank statement row was not found.');
            abort_if(DB::table('distributor_retailer_bank_reconciliations')->where('bank_statement_row_id', $bankRow->id)->exists(), 409, 'This bank statement transaction has already been reconciled.');

            $referenceField = null;
            if ((string) $bankRow->bank_transaction_reference === (string) $payment->payment_reference) {
                $referenceField = 'bank_transaction_reference';
            } elseif ((string) $bankRow->settlement_reference === (string) $payment->payment_reference) {
                $referenceField = 'settlement_reference';
            }
            abort_unless($referenceField !== null, 422, 'Bank transaction reference does not match the retailer receipt reference.');
            abort_unless(strtoupper((string) $bankRow->currency_code) === strtoupper((string) $payment->currency_code), 422, 'Bank transaction currency does not match the retailer receipt.');
            abort_unless((int) $bankRow->credit_amount_minor === (int) $payment->amount_minor, 422, 'Bank credit amount does not exactly match the retailer receipt.');

            $id = DB::table('distributor_retailer_bank_reconciliations')->insertGetId([
                'receipt_id' => $receipt,
                'bank_statement_row_id' => $bankRow->id,
                'matched_by' => $request->user()->id,
                'reference_match_field' => $referenceField,
                'matched_amount_minor' => (int) $payment->amount_minor,
                'currency_code' => strtoupper((string) $payment->currency_code),
                'matched_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'id' => $id,
                'receipt_id' => $receipt,
                'bank_statement_row_id' => (int) $bankRow->id,
                'bank_transaction_reference' => $bankRow->bank_transaction_reference,
                'amount_minor' => (int) $payment->amount_minor,
                'currency_code' => strtoupper((string) $payment->currency_code),
                'reference_match_field' => $referenceField,
                'matched_at' => now()->toISOString(),
            ];
        }, 3);

        return response()->json([
            'data' => $result,
            'message' => 'Retailer receipt reconciled to an imported bank statement credit. This confirms matching evidence only; no second ledger posting or credit adjustment was made.',
        ], 201);
    }

    public function retailerPaymentHistory(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'retailer_link_id' => ['sometimes', 'integer', 'min:1'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
        ]);
        $receipts = DB::table('distributor_retailer_payment_receipts as receipts')
            ->join('distributor_retailers as links', 'links.id', '=', 'receipts.retailer_link_id')
            ->leftJoin('businesses as retailers', 'retailers.id', '=', 'links.retailer_business_id')
            ->leftJoin('users', 'users.id', '=', 'receipts.recorded_by')
            ->leftJoin('distributor_retailer_bank_reconciliations as bank_matches', 'bank_matches.receipt_id', '=', 'receipts.id')
            ->leftJoin('bank_statement_rows as bank_rows', 'bank_rows.id', '=', 'bank_matches.bank_statement_row_id')
            ->leftJoin('bank_statement_batches as bank_batches', 'bank_batches.id', '=', 'bank_rows.batch_id')
            ->where('receipts.distributor_business_id', $business->id)
            ->when($filters['retailer_link_id'] ?? null, fn ($q, $v) => $q->where('receipts.retailer_link_id', $v))
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('receipts.currency_code', strtoupper($v)))
            ->orderByDesc('receipts.received_at')->orderByDesc('receipts.id')
            ->limit(100)
            ->get([
                'receipts.id', 'receipts.retailer_link_id', 'retailers.name as retailer_name',
                'receipts.currency_code', 'receipts.amount_minor', 'receipts.payment_channel',
                'receipts.payment_reference', 'receipts.received_at', 'receipts.notes',
                'users.name as recorded_by_name', 'bank_matches.matched_at as bank_reconciled_at',
                'bank_matches.reference_match_field', 'bank_rows.bank_transaction_reference',
                'bank_batches.bank_name', 'bank_batches.bank_account_ref',
            ]);
        $allocations = DB::table('distributor_retailer_payment_allocations as allocations')
            ->join('distributor_retailer_payment_receipts as receipts', 'receipts.id', '=', 'allocations.receipt_id')
            ->join('distributor_sales_orders as orders', 'orders.id', '=', 'allocations.sales_order_id')
            ->where('receipts.distributor_business_id', $business->id)
            ->whereIn('allocations.receipt_id', $receipts->pluck('id'))
            ->get(['allocations.receipt_id', 'orders.order_number', 'allocations.amount_minor']);
        return response()->json([
            'receipts' => $receipts,
            'allocations' => $allocations,
            'basis' => 'Receipts are operator-recorded and allocated FIFO to dispatched credit orders. They are not independently bank-matched unless separately reconciled against an imported bank statement.',
        ]);
    }


    public function retailerRecoveryActivities(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'retailer_link_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(['open', 'completed', 'cancelled'])],
            'due_only' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = DB::table('distributor_retailer_recovery_activities as activities')
            ->join('distributor_retailers as links', 'links.id', '=', 'activities.retailer_link_id')
            ->leftJoin('businesses as retailers', 'retailers.id', '=', 'links.retailer_business_id')
            ->leftJoin('users as creators', 'creators.id', '=', 'activities.created_by')
            ->leftJoin('users as assignees', 'assignees.id', '=', 'activities.assigned_to')
            ->where('activities.distributor_business_id', $business->id)
            ->when($filters['retailer_link_id'] ?? null, fn ($q, $v) => $q->where('activities.retailer_link_id', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('activities.status', $v))
            ->when(($filters['due_only'] ?? false) === true, fn ($q) => $q->where('activities.status', 'open')->whereNotNull('activities.next_action_at')->where('activities.next_action_at', '<=', now()))
            ->orderByRaw("CASE WHEN activities.status = 'open' THEN 0 ELSE 1 END")
            ->orderBy('activities.next_action_at')
            ->orderByDesc('activities.id');

        $activities = $query->paginate($filters['per_page'] ?? 50, [
            'activities.*', 'retailers.name as retailer_name',
            'creators.name as created_by_name', 'assignees.name as assigned_to_name',
        ]);

        $open = DB::table('distributor_retailer_recovery_activities')
            ->where('distributor_business_id', $business->id)->where('status', 'open');
        return response()->json([
            'activities' => $activities,
            'summary' => [
                'open_count' => (clone $open)->count(),
                'due_count' => (clone $open)->whereNotNull('next_action_at')->where('next_action_at', '<=', now())->count(),
                'promised_count' => (clone $open)->where('activity_type', 'promise_to_pay')->count(),
                'disputed_count' => (clone $open)->where('activity_type', 'dispute')->count(),
            ],
            'basis' => 'Recovery activities are follow-up records only. They do not initiate contact, collect funds, modify credit balances, or verify payment. Record an actual receipt separately in Retailer Collections.',
        ]);
    }

    public function storeRetailerRecoveryActivity(Request $request, Business $business, DistributorRetailer $retailer): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $retailer->distributor_business_id === (int) $business->id, 404);
        $data = $request->validate([
            'activity_type' => ['required', Rule::in(['reminder', 'phone_call', 'email', 'message', 'promise_to_pay', 'dispute', 'note'])],
            'subject' => ['required', 'string', 'min:3', 'max:160'],
            'details' => ['nullable', 'string', 'max:5000'],
            'contacted_at' => ['nullable', 'date'],
            'next_action_at' => ['nullable', 'date'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'promised_amount_minor' => ['nullable', 'integer', 'min:1', 'max:999999999999'],
            'promised_payment_date' => ['nullable', 'date'],
            'outcome' => ['nullable', Rule::in(['promised_to_pay', 'partial_payment', 'paid_off_platform', 'disputed', 'no_answer', 'unreachable', 'other'])],
        ]);

        if (($data['activity_type'] ?? null) === 'promise_to_pay') {
            abort_unless(!empty($data['promised_payment_date']), 422, 'A promised payment date is required for a promise-to-pay activity.');
            abort_unless(!empty($data['promised_amount_minor']), 422, 'A promised payment amount is required for a promise-to-pay activity.');
        }

        $member = null;
        if (!empty($data['assigned_to'])) {
            $member = DB::table('business_members')->where('business_id', $business->id)
                ->where('user_id', $data['assigned_to'])->where('status', 'active')->exists();
            abort_unless($member, 422, 'Assigned recovery owner must be an active member of this distributor business.');
        }

        $activityId = DB::table('distributor_retailer_recovery_activities')->insertGetId([
            'distributor_business_id' => $business->id,
            'retailer_link_id' => $retailer->id,
            'created_by' => $request->user()->id,
            'assigned_to' => $data['assigned_to'] ?? $request->user()->id,
            'activity_type' => $data['activity_type'],
            'status' => 'open',
            'subject' => trim($data['subject']),
            'details' => $data['details'] ?? null,
            'contacted_at' => $data['contacted_at'] ?? now(),
            'next_action_at' => $data['next_action_at'] ?? null,
            'promised_amount_minor' => $data['promised_amount_minor'] ?? null,
            'currency_code' => !empty($data['promised_amount_minor']) ? strtoupper($retailer->credit_currency) : null,
            'promised_payment_date' => $data['promised_payment_date'] ?? null,
            'outcome' => $data['outcome'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'data' => DB::table('distributor_retailer_recovery_activities')->where('id', $activityId)->first(),
            'message' => 'Retailer recovery follow-up recorded. No payment or credit balance was changed.',
        ], 201);
    }

    public function closeRetailerRecoveryActivity(Request $request, Business $business, int $activity): JsonResponse
    {
        $this->ensureDistributor($business);
        $data = $request->validate([
            'status' => ['required', Rule::in(['completed', 'cancelled'])],
            'outcome' => ['required', Rule::in(['promised_to_pay', 'partial_payment', 'paid_off_platform', 'disputed', 'no_answer', 'unreachable', 'other'])],
            'resolution_notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $updated = DB::transaction(function () use ($request, $business, $activity, $data): object {
            $row = DB::table('distributor_retailer_recovery_activities')
                ->where('distributor_business_id', $business->id)
                ->where('id', $activity)->lockForUpdate()->first();
            abort_unless($row, 404, 'Recovery activity was not found.');
            abort_unless($row->status === 'open', 409, 'Only open recovery activities can be closed.');
            DB::table('distributor_retailer_recovery_activities')->where('id', $activity)->update([
                'status' => $data['status'],
                'outcome' => $data['outcome'],
                'resolution_notes' => $data['resolution_notes'] ?? null,
                'closed_at' => now(),
                'updated_at' => now(),
            ]);
            return DB::table('distributor_retailer_recovery_activities')->where('id', $activity)->first();
        }, 3);

        return response()->json([
            'data' => $updated,
            'message' => 'Recovery activity closed. Any payment must still be recorded through the retailer payment collection workflow.',
        ]);
    }

    public function creditRisk(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'currency_code' => ['sometimes', 'string', 'size:3'],
        ]);

        $retailers = DistributorRetailer::query()
            ->where('distributor_business_id', $business->id)
            ->where('status', 'active')
            ->with('retailer:id,name')
            ->when($filters['currency_code'] ?? null, fn ($q, $v) => $q->where('credit_currency', strtoupper($v)))
            ->orderBy('id')->get();

        $orders = DistributorSalesOrder::query()
            ->where('distributor_business_id', $business->id)
            ->where('status', 'dispatched')
            ->where('payment_type', 'credit')
            ->whereNotNull('dispatched_at')
            ->get(['id', 'retailer_link_id', 'total_minor', 'currency_code', 'dispatched_at']);

        $today = today();
        $rows = $retailers->map(function (DistributorRetailer $retailer) use ($orders, $today): array {
            $terms = (string) $retailer->payment_terms;
            $days = match ($terms) {
                'net_7' => 7, 'net_15' => 15, 'net_30' => 30, 'net_60' => 60, default => 0,
            };
            $retailerOrders = $orders->where('retailer_link_id', $retailer->id)
                ->where('currency_code', $retailer->credit_currency);
            $overdue = 0;
            $dueSoon = 0;
            $oldestDue = null;
            foreach ($retailerOrders as $order) {
                $allocated = (int) DB::table('distributor_retailer_payment_allocations')
                    ->where('sales_order_id', $order->id)->sum('amount_minor');
                $openAmount = max(0, (int) $order->total_minor - $allocated);
                if ($openAmount === 0) {
                    continue;
                }
                $dueDate = \Carbon\CarbonImmutable::parse($order->dispatched_at)->addDays($days)->startOfDay();
                if ($days > 0 && $dueDate->lt($today)) {
                    $overdue += $openAmount;
                    $oldestDue = $oldestDue === null || $dueDate->lt($oldestDue) ? $dueDate : $oldestDue;
                } elseif ($days > 0 && $dueDate->lte($today->copy()->addDays(7))) {
                    $dueSoon += $openAmount;
                }
            }
            $limit = (int) $retailer->credit_limit_minor;
            $used = (int) $retailer->credit_used_minor;
            $utilization = $limit > 0 ? (int) floor(($used / $limit) * 100) : ($used > 0 ? 100 : 0);
            $risk = $overdue > 0 || $utilization >= 90 ? 'high' : ($utilization >= 70 || $dueSoon > 0 ? 'medium' : 'low');
            return [
                'retailer_link_id' => (int) $retailer->id,
                'retailer_name' => $retailer->retailer?->name ?? 'Retailer',
                'currency_code' => strtoupper($retailer->credit_currency),
                'payment_terms' => $terms,
                'credit_limit_minor' => $limit,
                'credit_used_minor' => $used,
                'credit_reserved_minor' => (int) $retailer->credit_reserved_minor,
                'utilization_percent' => $utilization,
                'overdue_minor' => $overdue,
                'due_within_7_days_minor' => $dueSoon,
                'oldest_overdue_due_date' => $oldestDue?->toDateString(),
                'risk_level' => $risk,
            ];
        })->sortByDesc(fn (array $row): int => match ($row['risk_level']) { 'high' => 3, 'medium' => 2, default => 1 })
          ->values();

        return response()->json([
            'retailers' => $rows,
            'summary' => [
                'high_risk_count' => $rows->where('risk_level', 'high')->count(),
                'medium_risk_count' => $rows->where('risk_level', 'medium')->count(),
                'low_risk_count' => $rows->where('risk_level', 'low')->count(),
                'overdue_by_currency' => $rows->groupBy('currency_code')->map(fn ($group, $currency): array => [
                    'currency_code' => $currency,
                    'overdue_minor' => (int) $group->sum('overdue_minor'),
                    'due_within_7_days_minor' => (int) $group->sum('due_within_7_days_minor'),
                ])->values(),
            ],
            'basis' => 'Risk is an operational indicator based on current credit utilization and dispatched credit orders. Order due dates are estimated from dispatch date plus the retailer payment terms. No repayment records are currently allocated against individual orders; therefore overdue amounts are gross order exposure and may overstate arrears where off-system repayments occurred. This report does not initiate collection or change credit balances.',
        ]);
    }

    public function updateCredit(Request $request, Business $business, DistributorRetailer $retailer): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $retailer->distributor_business_id === (int) $business->id, 404);
        $data = $request->validate([
            'credit_limit_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'credit_currency' => ['required', 'string', 'size:3'],
            'payment_terms' => ['required', Rule::in(['prepaid', 'net_7', 'net_15', 'net_30', 'net_60'])],
            'note' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $updated = DB::transaction(function () use ($request, $business, $retailer, $data): DistributorRetailer {
            $locked = DistributorRetailer::query()->where('distributor_business_id', $business->id)->lockForUpdate()->findOrFail($retailer->id);
            abort_if((int) $locked->credit_used_minor + (int) $locked->credit_reserved_minor > (int) $data['credit_limit_minor'], 422, 'New credit limit cannot be below used plus reserved credit.');
            abort_if(($locked->credit_currency !== strtoupper($data['credit_currency']) || $locked->payment_terms !== $data['payment_terms']) && ((int) $locked->credit_used_minor > 0 || (int) $locked->credit_reserved_minor > 0), 422, 'Currency or payment terms cannot change while credit is outstanding or reserved.');
            DB::table('distributor_retailer_credit_facility_audits')->insert([
                'retailer_link_id' => $locked->id,
                'previous_limit_minor' => $locked->credit_limit_minor,
                'new_limit_minor' => $data['credit_limit_minor'],
                'previous_currency' => $locked->credit_currency,
                'new_currency' => strtoupper($data['credit_currency']),
                'previous_terms' => $locked->payment_terms,
                'new_terms' => $data['payment_terms'],
                'change_note' => $data['note'],
                'changed_by' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $locked->update([
                'credit_limit_minor' => $data['credit_limit_minor'],
                'credit_currency' => strtoupper($data['credit_currency']),
                'payment_terms' => $data['payment_terms'],
            ]);
            return $locked->fresh(['retailer:id,name']);
        });

        return response()->json(['retailer' => $updated, 'message' => 'Credit facility updated. Note: this configures terms only; it does not record or initiate a payment.']);
    }
}

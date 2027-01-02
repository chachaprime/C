<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\DistributorRetailer;
use App\Models\DistributorSalesOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RetailerWholesaleController extends Controller
{
    private function ensureRetailer(Business $business): void
    {
        abort_unless($business->business_type === 'seller', 404);
    }

    public function index(Request $request, Business $business): JsonResponse
    {
        $this->ensureRetailer($business);

        $links = DistributorRetailer::query()
            ->where('retailer_business_id', $business->id)
            ->where('status', 'active')
            ->with('distributor:id,name,slug')
            ->orderBy('id')
            ->get();

        $orders = DistributorSalesOrder::query()
            ->whereIn('retailer_link_id', $links->pluck('id'))
            ->with(['distributor:id,name,slug', 'items:id,sales_order_id,product_id,product_name,sku,quantity,unit_price_minor,line_total_minor', 'delivery.events'])
            ->latest()
            ->paginate(min(max((int) $request->query('per_page', 20), 1), 50));

        $creditLedger = DB::table('distributor_retailer_credit_ledger as ledger')
            ->join('distributor_retailers as links', 'links.id', '=', 'ledger.retailer_link_id')
            ->leftJoin('distributor_sales_orders as sales_orders', 'sales_orders.id', '=', 'ledger.sales_order_id')
            ->where('links.retailer_business_id', $business->id)
            ->where('links.status', 'active')
            ->orderByDesc('ledger.created_at')
            ->limit(50)
            ->get([
                'ledger.id', 'ledger.retailer_link_id', 'ledger.sales_order_id',
                'ledger.entry_type', 'ledger.amount_minor', 'ledger.balance_before_minor',
                'ledger.balance_after_minor', 'ledger.currency_code', 'ledger.reference',
                'ledger.notes', 'ledger.created_at',
                'sales_orders.order_number',
            ]);

        return response()->json([
            'distributors' => $links,
            'orders' => $orders,
            'credit_ledger' => $creditLedger,
        ]);
    }

    public function reorder(Request $request, Business $business, DistributorSalesOrder $order): JsonResponse
    {
        $this->ensureRetailer($business);

        $newOrder = DB::transaction(function () use ($request, $business, $order): DistributorSalesOrder {
            $source = DistributorSalesOrder::query()
                ->with('items')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $retailer = DistributorRetailer::query()
                ->whereKey($source->retailer_link_id)
                ->where('retailer_business_id', $business->id)
                ->where('distributor_business_id', $source->distributor_business_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($retailer->status === 'active', 422, 'This distributor relationship is not active.');
            abort_unless($source->status === 'dispatched', 422, 'Only a previously dispatched wholesale order can be reordered.');

            $distributor = Business::query()->findOrFail($source->distributor_business_id);
            abort_unless($distributor->status === 'active' && $distributor->business_type === 'distributor', 422, 'This distributor is not currently active.');

            $lines = $source->items;
            abort_if($lines->isEmpty(), 422, 'The original order has no items.');

            $productIds = $lines->pluck('product_id')->unique();
            $products = DB::table('products')
                ->where('business_id', $distributor->id)
                ->where('status', 'active')
                ->whereIn('id', $productIds)
                ->pluck('id')
                ->all();
            abort_unless(count($products) === $productIds->count(), 422, 'One or more products are no longer available from this distributor.');

            $subtotal = 0;
            $newLines = [];
            foreach ($lines as $line) {
                $lineTotal = (int) $line->quantity * (int) $line->unit_price_minor;
                abort_if($lineTotal > 999999999999 || $subtotal > 999999999999 - $lineTotal, 422, 'Wholesale order total exceeds the supported limit.');
                $subtotal += $lineTotal;
                $newLines[] = [
                    'product_id' => $line->product_id,
                    'product_name' => $line->product_name,
                    'sku' => $line->sku,
                    'quantity' => $line->quantity,
                    'unit_price_minor' => $line->unit_price_minor,
                    'line_total_minor' => $lineTotal,
                ];
            }

            if ($source->payment_type === 'credit') {
                abort_unless($retailer->payment_terms !== 'prepaid', 422, 'Credit terms are no longer enabled for this retailer.');
                abort_unless($retailer->credit_currency === $source->currency_code, 422, 'The original order currency no longer matches the credit facility.');
                $available = (int) $retailer->credit_limit_minor - (int) $retailer->credit_used_minor - (int) $retailer->credit_reserved_minor;
                abort_if($subtotal > $available, 422, 'Insufficient available credit to reorder.');
                $retailer->increment('credit_reserved_minor', $subtotal);
            }

            $reorder = DistributorSalesOrder::query()->create([
                'distributor_business_id' => $source->distributor_business_id,
                'retailer_link_id' => $retailer->id,
                'warehouse_id' => $source->warehouse_id,
                'order_number' => 'DSO-'.now()->format('ymd').'-'.strtoupper(bin2hex(random_bytes(4))),
                'currency_code' => $source->currency_code,
                'payment_type' => $source->payment_type,
                'status' => 'draft',
                'subtotal_minor' => $subtotal,
                'total_minor' => $subtotal,
                'retailer_note' => 'Reorder of '.$source->order_number,
                'created_by' => $request->user()->id,
            ]);
            $reorder->items()->createMany($newLines);

            return $reorder->load(['distributor:id,name,slug', 'retailerLink', 'items']);
        });

        return response()->json([
            'order' => $newOrder,
            'message' => 'Reorder created as a draft. The distributor must approve it; stock is checked at dispatch.',
        ], 201);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminInventoryValuationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters=$request->validate([
            'business_id'=>['required','integer','exists:businesses,id'],
            'warehouse_id'=>['sometimes','integer',Rule::exists('warehouses','id')->where('business_id',$request->input('business_id'))],
            'currency_code'=>['sometimes','regex:/^[A-Za-z]{3}$/'],
            'per_page'=>['sometimes','integer','min:1','max:100'],
        ]);
        $businessId=(int)$filters['business_id'];
        $layerQuery=DB::table('inventory_cost_layers')
            ->select('warehouse_id','product_id','product_variant_id','currency_code')
            ->selectRaw('SUM(quantity_received) as layer_quantity_received')
            ->selectRaw('SUM(quantity_remaining) as layer_quantity_remaining')
            ->selectRaw('SUM(remaining_value_minor) as layer_value_minor')
            ->selectRaw('CASE WHEN SUM(quantity_remaining)>0 THEN SUM(remaining_value_minor)/SUM(quantity_remaining) ELSE 0 END as weighted_average_unit_cost_minor')
            ->where('business_id',$businessId)
            ->when($filters['warehouse_id']??null,fn($q,$v)=>$q->where('warehouse_id',$v))
            ->when($filters['currency_code']??null,fn($q,$v)=>$q->where('currency_code',strtoupper($v)))
            ->groupBy('warehouse_id','product_id','product_variant_id','currency_code');

        $normal=DB::table('warehouse_stocks as stocks')
            ->join('warehouses','warehouses.id','=','stocks.warehouse_id')
            ->join('products','products.id','=','stocks.product_id')
            ->leftJoinSub(clone $layerQuery,'layers',function($join){
                $join->on('layers.warehouse_id','=','stocks.warehouse_id')
                    ->on('layers.product_id','=','stocks.product_id')
                    ->whereNull('layers.product_variant_id');
            })
            ->where('warehouses.business_id',$businessId)
            ->whereNull('products.deleted_at')
            ->when($filters['warehouse_id']??null,fn($q,$v)=>$q->where('stocks.warehouse_id',$v))
            ->selectRaw("stocks.warehouse_id, warehouses.name as warehouse_name, products.id as product_id, products.name as product_name, products.sku, NULL as product_variant_id, NULL as variant_name, stocks.quantity as on_hand_quantity, layers.currency_code, COALESCE(layers.layer_quantity_received,0) as layer_quantity_received, COALESCE(layers.layer_quantity_remaining,0) as layer_quantity_remaining, COALESCE(layers.layer_value_minor,0) as layer_value_minor, COALESCE(layers.weighted_average_unit_cost_minor,0) as weighted_average_unit_cost_minor");

        $variants=DB::table('warehouse_variant_stocks as stocks')
            ->join('warehouses','warehouses.id','=','stocks.warehouse_id')
            ->join('products','products.id','=','stocks.product_id')
            ->join('product_variants as variants','variants.id','=','stocks.product_variant_id')
            ->leftJoinSub(clone $layerQuery,'layers',function($join){
                $join->on('layers.warehouse_id','=','stocks.warehouse_id')
                    ->on('layers.product_id','=','stocks.product_id')
                    ->on('layers.product_variant_id','=','stocks.product_variant_id');
            })
            ->where('warehouses.business_id',$businessId)
            ->whereNull('products.deleted_at')->whereNull('variants.deleted_at')
            ->when($filters['warehouse_id']??null,fn($q,$v)=>$q->where('stocks.warehouse_id',$v))
            ->selectRaw("stocks.warehouse_id, warehouses.name as warehouse_name, products.id as product_id, products.name as product_name, products.sku, variants.id as product_variant_id, variants.name as variant_name, stocks.quantity as on_hand_quantity, layers.currency_code, COALESCE(layers.layer_quantity_received,0) as layer_quantity_received, COALESCE(layers.layer_quantity_remaining,0) as layer_quantity_remaining, COALESCE(layers.layer_value_minor,0) as layer_value_minor, COALESCE(layers.weighted_average_unit_cost_minor,0) as weighted_average_unit_cost_minor");

        $rows=$normal->unionAll($variants)->orderBy('warehouse_id')->orderBy('product_id')->paginate($filters['per_page']??50);
        $rows->getCollection()->transform(function($row):array{
            $onHand=(int)$row->on_hand_quantity;$layerQty=(int)$row->layer_quantity_remaining;
            return [
                'warehouse_id'=>(int)$row->warehouse_id,'warehouse_name'=>$row->warehouse_name,
                'product_id'=>(int)$row->product_id,'product_name'=>$row->product_name,'sku'=>$row->sku,
                'product_variant_id'=>$row->product_variant_id?(int)$row->product_variant_id:null,'variant_name'=>$row->variant_name,
                'currency_code'=>$row->currency_code,'on_hand_quantity'=>$onHand,
                'layer_quantity_received'=>(int)$row->layer_quantity_received,'layer_quantity_remaining'=>$layerQty,
                'costed_value_minor'=>(int)$row->layer_value_minor,
                'weighted_average_unit_cost_minor'=>(int)$row->weighted_average_unit_cost_minor,
                'quantity_variance'=>$layerQty-$onHand,
                'valuation_status'=>$layerQty===$onHand?'quantity_aligned':($layerQty<$onHand?'stock_without_cost_layer':'cost_layers_exceed_stock'),
            ];
        });
        $ledger=DB::table('payment_ledger_postings as postings')
            ->join('payment_ledger_journals as journals','journals.id','=','postings.journal_id')
            ->leftJoin('supplier_invoices as invoices',function($join){
                $join->on('invoices.id','=','journals.source_id')->where('journals.source_type','=','supplier_invoice_approval');
            })
            ->leftJoin('purchase_orders as invoice_orders','invoice_orders.id','=','invoices.purchase_order_id')
            ->leftJoin('warehouse_movements as dispatch_movements',function($join){
                $join->on('dispatch_movements.id','=','journals.source_id')->whereIn('journals.source_type',['warehouse_dispatch_cogs','warehouse_dispatch_return']);
            })
            ->where('journals.status','posted')->where('postings.account_code','inventory_asset')
            ->where(function($query) use ($businessId){
                $query->where('invoice_orders.business_id',$businessId)
                    ->orWhere('dispatch_movements.business_id',$businessId);
            })
            ->when($filters['warehouse_id']??null,function($query,$warehouseId){
                $query->where(function($nested) use ($warehouseId){
                    $nested->where('invoice_orders.warehouse_id',$warehouseId)
                        ->orWhere('dispatch_movements.warehouse_id',$warehouseId);
                });
            })
            ->when($filters['currency_code']??null,fn($q,$v)=>$q->where('postings.currency_code',strtoupper($v)))
            ->select('postings.currency_code')
            ->selectRaw("SUM(CASE WHEN postings.direction='debit' THEN postings.amount_minor ELSE -postings.amount_minor END) as inventory_asset_balance_minor")
            ->groupBy('postings.currency_code')->get();
        $layerTotals=DB::table('inventory_cost_layers')->where('business_id',$businessId)
            ->when($filters['warehouse_id']??null,fn($q,$v)=>$q->where('warehouse_id',$v))
            ->when($filters['currency_code']??null,fn($q,$v)=>$q->where('currency_code',strtoupper($v)))
            ->select('currency_code')->selectRaw('SUM(remaining_value_minor) as layer_value_minor')
            ->groupBy('currency_code')->get();
        return response()->json([
            'business_id'=>$businessId,'inventory'=>$rows,
            'cost_layer_totals_by_currency'=>$layerTotals,
            'inventory_ledger_by_currency'=>$ledger,
            'method'=>'FIFO receipt cost layers; dispatch consumes recorded layers and posts COGS by currency.',
            'notice'=>'This report compares remaining cost-layer quantities with current warehouse stock and includes posted dispatch COGS credits and customer-return reversals in the inventory asset ledger balance. Historical or partially dispatched stock without approved supplier invoice layers remains uncosted. It is not a statutory inventory statement; multiple currencies are shown separately and must not be added together.',
        ]);
    }
}

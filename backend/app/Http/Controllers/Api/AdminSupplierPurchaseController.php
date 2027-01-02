<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryMovement;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceEvent;
use App\Models\SupplierInvoicePayment;
use App\Services\Inventory\InventoryCostLayerService;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use App\Models\WarehouseStock;
use App\Models\WarehouseVariantStock;
use App\Models\WarehouseStockBatch;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminSupplierPurchaseController extends Controller
{
    public function stockBatches(Request $request): JsonResponse
    {
        $data=$request->validate([
            'business_id'=>['required','integer','exists:businesses,id'],
            'warehouse_id'=>['sometimes','integer','exists:warehouses,id'],
            'expiry_status'=>['sometimes',Rule::in(['all','expired','near_expiry','no_expiry'])],
            'days'=>['sometimes','integer','min:1','max:365'],
            'search'=>['sometimes','string','max:120'],
            'per_page'=>['sometimes','integer','min:1','max:100'],
        ]);
        $today=now()->toDateString();
        $until=now()->addDays($data['days']??30)->toDateString();
        $rows=WarehouseStockBatch::query()
            ->where('business_id',$data['business_id'])
            ->where('quantity_remaining','>',0)
            ->when($data['warehouse_id']??null,fn($q,$v)=>$q->where('warehouse_id',$v))
            ->when(($data['expiry_status']??'all')==='expired',fn($q)=>$q->whereNotNull('expiry_date')->whereDate('expiry_date','<',$today))
            ->when(($data['expiry_status']??'all')==='near_expiry',fn($q)=>$q->whereNotNull('expiry_date')->whereDate('expiry_date','>=',$today)->whereDate('expiry_date','<=',$until))
            ->when(($data['expiry_status']??'all')==='no_expiry',fn($q)=>$q->whereNull('expiry_date'))
            ->when($data['search']??null,fn($q,$v)=>$q->where(fn($s)=>$s->where('batch_number','like',"%{$v}%")->orWhereHas('product',fn($p)=>$p->where('name','like',"%{$v}%")->orWhere('sku','like',"%{$v}%"))))
            ->with(['warehouse:id,name,code','product:id,name,sku','variant:id,name,sku'])
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expiry_date')->orderBy('received_at')
            ->paginate($data['per_page']??50);
        return response()->json([
            'batches'=>$rows,
            'summary'=>[
                'expired'=>WarehouseStockBatch::query()->where('business_id',$data['business_id'])->where('quantity_remaining','>',0)->whereNotNull('expiry_date')->whereDate('expiry_date','<',$today)->count(),
                'near_expiry'=>WarehouseStockBatch::query()->where('business_id',$data['business_id'])->where('quantity_remaining','>',0)->whereNotNull('expiry_date')->whereDate('expiry_date','>=',$today)->whereDate('expiry_date','<=',$until)->count(),
                'no_expiry'=>WarehouseStockBatch::query()->where('business_id',$data['business_id'])->where('quantity_remaining','>',0)->whereNull('expiry_date')->count(),
            ],
            'near_expiry_days'=>$data['days']??30,
        ]);
    }

    public function suppliers(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'status' => ['sometimes', Rule::in(['pending_review','active','suspended'])],
            'search' => ['sometimes','string','max:120'],
        ]);
        $rows = Supplier::query()->where('business_id',$data['business_id'])
            ->when($data['status'] ?? null,fn($q,$v)=>$q->where('status',$v))
            ->when($data['search'] ?? null,fn($q,$v)=>$q->where(fn($s)=>$s->where('name','like',"%{$v}%")->orWhere('supplier_code','like',"%{$v}%")))
            ->withCount('purchaseOrders')->orderBy('name')->paginate(30);
        return response()->json($rows);
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        $data=$request->validate([
            'business_id'=>['required','integer','exists:businesses,id'],
            'supplier_code'=>['required','string','max:40'],
            'name'=>['required','string','max:180'],
            'contact_name'=>['nullable','string','max:120'],
            'email'=>['nullable','email','max:180'],
            'phone'=>['nullable','string','max:40'],
            'country_code'=>['nullable','regex:/^[A-Za-z]{2}$/'],
            'tax_registration_ref'=>['nullable','string','max:100'],
            'address'=>['nullable','string','max:500'],
        ]);
        $supplier=Supplier::query()->create([...$data,'supplier_code'=>strtoupper(trim($data['supplier_code'])),'country_code'=>isset($data['country_code'])?strtoupper($data['country_code']):null,'status'=>'pending_review','created_by'=>$request->user()->id]);
        return response()->json(['supplier'=>$supplier,'message'=>'Supplier submitted for verification. Supplier is not yet eligible for purchase orders.'],201);
    }

    public function reviewSupplier(Request $request,Supplier $supplier): JsonResponse
    {
        $data=$request->validate(['decision'=>['required',Rule::in(['active','suspended'])],'note'=>['required','string','min:5','max:1000']]);
        abort_unless($supplier->status==='pending_review'||$supplier->status==='active'||$supplier->status==='suspended',409);
        $supplier->update(['status'=>$data['decision']]);
        return response()->json(['supplier'=>$supplier->fresh(),'review_note'=>$data['note']]);
    }

    public function purchaseOrders(Request $request): JsonResponse
    {
        $data=$request->validate([
            'business_id'=>['required','integer','exists:businesses,id'],
            'status'=>['sometimes',Rule::in(['draft','approved','partially_received','received','cancelled'])],
            'currency_code'=>['sometimes','string','size:3'],
        ]);
        $rows=PurchaseOrder::query()->where('business_id',$data['business_id'])
            ->when($data['status']??null,fn($q,$v)=>$q->where('status',$v))
            ->when($data['currency_code']??null,fn($q,$v)=>$q->where('currency_code',strtoupper($v)))
            ->with(['supplier:id,supplier_code,name,status','warehouse:id,name,code','items.product:id,name,sku','items.variant:id,name,sku','receipts.items.purchaseOrderItem.product:id,name,sku'])
            ->withCount('receipts')->latest()->paginate(25);
        return response()->json($rows);
    }

    public function storePurchaseOrder(Request $request): JsonResponse
    {
        $data=$request->validate([
            'business_id'=>['required','integer','exists:businesses,id'],
            'supplier_id'=>['required','integer','exists:suppliers,id'],
            'warehouse_id'=>['required','integer','exists:warehouses,id'],
            'currency_code'=>['required','regex:/^[A-Za-z]{3}$/'],
            'expected_at'=>['nullable','date'],
            'payment_terms'=>['nullable','string','max:160'],
            'notes'=>['nullable','string','max:4000'],
            'items'=>['required','array','min:1','max:200'],
            'items.*.product_id'=>['required','integer','exists:products,id'],
            'items.*.product_variant_id'=>['nullable','integer','exists:product_variants,id'],
            'items.*.ordered_quantity'=>['required','integer','min:1','max:1000000'],
            'items.*.unit_cost_minor'=>['required','integer','min:0','max:999999999999'],
        ]);
        $po=DB::transaction(function()use($data,$request):PurchaseOrder{
            $supplier=Supplier::query()->whereKey($data['supplier_id'])->where('business_id',$data['business_id'])->lockForUpdate()->firstOrFail();
            abort_unless($supplier->status==='active',422,'Supplier must be verified and active before a purchase order can be created.');
            $warehouse=Warehouse::query()->whereKey($data['warehouse_id'])->where('business_id',$data['business_id'])->where('is_active',true)->firstOrFail();
            foreach($data['items'] as $line){
                $product=Product::query()->whereKey($line['product_id'])->where('business_id',$data['business_id'])->firstOrFail();
                if(!empty($line['product_variant_id'])) ProductVariant::query()->whereKey($line['product_variant_id'])->where('product_id',$product->id)->firstOrFail();
            }
            $po=PurchaseOrder::query()->create([
                'business_id'=>$data['business_id'],'supplier_id'=>$supplier->id,'warehouse_id'=>$warehouse->id,
                'po_number'=>'CH-PO-'.Str::upper((string)Str::ulid()),'currency_code'=>strtoupper($data['currency_code']),
                'status'=>'draft','expected_at'=>$data['expected_at']??null,'payment_terms'=>$data['payment_terms']??null,
                'notes'=>$data['notes']??null,'created_by'=>$request->user()->id,
            ]);
            foreach($data['items'] as $line) $po->items()->create($line+['received_quantity'=>0]);
            return $po->load(['supplier','warehouse','items.product','items.variant']);
        });
        return response()->json(['purchase_order'=>$po,'message'=>'Draft purchase order created. It has not been sent to the supplier or posted to accounting.'],201);
    }

    public function approvePurchaseOrder(Request $request,PurchaseOrder $purchaseOrder):JsonResponse
    {
        $data=$request->validate(['note'=>['required','string','min:5','max:1000']]);
        $po=DB::transaction(function()use($request,$purchaseOrder):PurchaseOrder{
            $po=PurchaseOrder::query()->whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();
            abort_unless($po->status==='draft',409,'Only draft purchase orders can be approved.');
            abort_if($po->created_by===$request->user()->id,403,'The creator cannot approve their own purchase order.');
            abort_unless($po->supplier()->where('status','active')->exists(),422,'Supplier is not active.');
            $po->update(['status'=>'approved','approved_by'=>$request->user()->id,'approved_at'=>now()]);
            return $po->fresh()->load(['supplier','warehouse','items.product','items.variant']);
        });
        return response()->json(['purchase_order'=>$po,'message'=>'Purchase order approved. No supplier payment or stock receipt has occurred.']);
    }


    public function supplierPaymentImportRows(Request $request): JsonResponse
    {
        $data=$request->validate([
            'status'=>['sometimes',Rule::in(['matched','review_required'])],
            'per_page'=>['sometimes','integer','min:1','max:100'],
        ]);
        $rows=DB::table('supplier_payment_import_rows as rows')
            ->join('supplier_payment_imports as batches','batches.id','=','rows.supplier_payment_import_id')
            ->leftJoin('supplier_invoices as invoices','invoices.id','=','rows.supplier_invoice_id')
            ->leftJoin('suppliers','suppliers.id','=','invoices.supplier_id')
            ->when($data['status']??null,fn($q,$v)=>$q->where('rows.status',$v))
            ->select([
                'rows.id','rows.supplier_code','rows.invoice_number','rows.bank_transaction_reference',
                'rows.currency_code','rows.amount_minor','rows.value_date','rows.status','rows.issues',
                'rows.supplier_invoice_id','rows.supplier_invoice_payment_id',
                'batches.bank_account_ref','batches.statement_file_sha256','batches.imported_at',
                'suppliers.name as supplier_name','invoices.status as invoice_status',
            ])->orderByDesc('rows.id')->paginate($data['per_page']??50);
        return response()->json($rows);
    }

    public function supplierInvoices(Request $request): JsonResponse
    {
        $data=$request->validate([
            'business_id'=>['required','integer','exists:businesses,id'],
            'status'=>['sometimes',Rule::in(['pending_review','approved','partially_paid','paid','rejected'])],
            'currency_code'=>['sometimes','regex:/^[A-Za-z]{3}$/'],
        ]);
        $rows=SupplierInvoice::query()->where('business_id',$data['business_id'])
            ->when($data['status']??null,fn($q,$v)=>$q->where('status',$v))
            ->when($data['currency_code']??null,fn($q,$v)=>$q->where('currency_code',strtoupper($v)))
            ->with(['supplier:id,supplier_code,name','purchaseOrder:id,po_number','items.purchaseOrderItem.product:id,name,sku','payments'])
            ->withCount('payments')->latest()->paginate(30);
        $totals=SupplierInvoice::query()->where('business_id',$data['business_id'])
            ->whereIn('status',['approved','partially_paid'])
            ->select('currency_code')->selectRaw('SUM(total_minor-paid_minor) as outstanding_minor')
            ->groupBy('currency_code')->get();
        return response()->json(['invoices'=>$rows,'outstanding_by_currency'=>$totals]);
    }

    public function storeSupplierInvoice(Request $request): JsonResponse
    {
        $data=$request->validate([
            'business_id'=>['required','integer','exists:businesses,id'],
            'purchase_order_id'=>['required','integer','exists:purchase_orders,id'],
            'invoice_number'=>['required','string','max:120'],
            'invoice_date'=>['required','date'],
            'due_date'=>['nullable','date','after_or_equal:invoice_date'],
            'evidence_note'=>['nullable','string','max:4000'],
            'items'=>['required','array','min:1','max:200'],
            'items.*.purchase_order_item_id'=>['required','integer','exists:purchase_order_items,id','distinct'],
            'items.*.quantity_invoiced'=>['required','integer','min:1','max:1000000'],
        ]);
        $invoice=DB::transaction(function()use($data,$request):SupplierInvoice{
            $po=PurchaseOrder::query()->whereKey($data['purchase_order_id'])
                ->where('business_id',$data['business_id'])->lockForUpdate()->firstOrFail();
            abort_unless(in_array($po->status,['partially_received','received'],true),422,'Supplier invoices require an approved purchase order with goods received.');
            $supplier=Supplier::query()->whereKey($po->supplier_id)->where('business_id',$po->business_id)->firstOrFail();
            abort_unless($supplier->status==='active',422,'Supplier must remain active.');
            $total=0;$lines=[];
            foreach($data['items'] as $line){
                $poItem=PurchaseOrderItem::query()->whereKey($line['purchase_order_item_id'])
                    ->where('purchase_order_id',$po->id)->lockForUpdate()->firstOrFail();
                $qty=(int)$line['quantity_invoiced'];
                abort_if($poItem->received_quantity<1,422,'An invoice line cannot be created before goods are received.');
                $already=(int)DB::table('supplier_invoice_items')
                    ->join('supplier_invoices','supplier_invoices.id','=','supplier_invoice_items.supplier_invoice_id')
                    ->where('supplier_invoice_items.purchase_order_item_id',$poItem->id)
                    ->whereNotIn('supplier_invoices.status',['rejected'])
                    ->sum('supplier_invoice_items.quantity_invoiced');
                abort_if($already+$qty>(int)$poItem->received_quantity,422,'Invoiced quantity exceeds received quantity for a purchase order line.');
                $unit=(int)$poItem->unit_cost_minor;
                abort_if($unit>0 && $qty>intdiv(PHP_INT_MAX,$unit),422,'Invoice line amount is too large.');
                $lineTotal=$qty*$unit;
                abort_if($total>PHP_INT_MAX-$lineTotal,422,'Invoice total is too large.');
                $total+=$lineTotal;
                $lines[]=['purchase_order_item_id'=>$poItem->id,'quantity_invoiced'=>$qty,'unit_cost_minor'=>$unit,'line_total_minor'=>$lineTotal];
            }
            abort_if($total<1,422,'Invoice total must be greater than zero.');
            $invoice=SupplierInvoice::query()->create([
                'business_id'=>$po->business_id,'supplier_id'=>$supplier->id,'purchase_order_id'=>$po->id,
                'invoice_number'=>trim($data['invoice_number']),'currency_code'=>$po->currency_code,
                'total_minor'=>$total,'paid_minor'=>0,'invoice_date'=>$data['invoice_date'],'due_date'=>$data['due_date']??null,
                'status'=>'pending_review','evidence_note'=>$data['evidence_note']??null,'created_by'=>$request->user()->id,
            ]);
            $invoice->items()->createMany($lines);
            SupplierInvoiceEvent::query()->create(['supplier_invoice_id'=>$invoice->id,'event_type'=>'submitted','to_status'=>'pending_review','note'=>$data['evidence_note']??null,'actor_id'=>$request->user()->id,'created_at'=>now()]);
            return $invoice->load(['supplier','purchaseOrder','items.purchaseOrderItem.product']);
        });
        return response()->json(['invoice'=>$invoice,'message'=>'Supplier invoice submitted for three-way review against purchase order and received quantities. No payable journal or payment has been created.'],201);
    }

    public function reviewSupplierInvoice(Request $request,SupplierInvoice $supplierInvoice): JsonResponse
    {
        $data=$request->validate(['decision'=>['required',Rule::in(['approved','rejected'])],'note'=>['required','string','min:5','max:2000']]);
        $invoice=DB::transaction(function()use($request,$supplierInvoice,$data):SupplierInvoice{
            $row=SupplierInvoice::query()->whereKey($supplierInvoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($row->status==='pending_review',409,'Only pending supplier invoices can be reviewed.');
            abort_if($row->created_by===$request->user()->id,403,'The invoice submitter cannot approve their own invoice.');
            $from=$row->status;
            $row->update(['status'=>$data['decision'],'reviewed_by'=>$request->user()->id,'reviewed_at'=>now()]);
            if($data['decision']==='approved'){
                $now=now();
                $journal=\App\Models\PaymentLedgerJournal::query()->firstOrCreate(
                    ['source_type'=>'supplier_invoice_approval','source_id'=>$row->id],
                    ['journal_number'=>'CH-SINV-'.$row->id,'currency_code'=>$row->currency_code,'effective_at'=>$row->invoice_date,'recorded_at'=>$now,'status'=>'posted','metadata'=>['supplier_id'=>$row->supplier_id,'purchase_order_id'=>$row->purchase_order_id]]
                );
                if($journal->wasRecentlyCreated){
                    $journal->postings()->createMany([
                        ['account_code'=>'inventory_asset','direction'=>'debit','amount_minor'=>$row->total_minor,'currency_code'=>$row->currency_code,'created_at'=>$now],
                        ['account_code'=>'supplier_accounts_payable','direction'=>'credit','amount_minor'=>$row->total_minor,'currency_code'=>$row->currency_code,'created_at'=>$now],
                    ]);
                }
                app(InventoryCostLayerService::class)->createForApprovedInvoice($row);
            }
            SupplierInvoiceEvent::query()->create(['supplier_invoice_id'=>$row->id,'event_type'=>'reviewed','from_status'=>$from,'to_status'=>$data['decision'],'note'=>$data['note'],'actor_id'=>$request->user()->id,'created_at'=>now()]);
            return $row->fresh()->load(['supplier','purchaseOrder','items.purchaseOrderItem.product']);
        });
        return response()->json(['invoice'=>$invoice,'message'=>$data['decision']==='approved'?'Invoice approved and inventory asset / supplier payable journal posted.':'Invoice rejected; no payable journal was posted.']);
    }

    public function importSupplierPayments(Request $request): JsonResponse
    {
        $data=$request->validate([
            'bank_account_ref'=>['required','string','max:128'],
            'statement'=>['required','file','mimes:csv,txt','max:10240'],
        ]);
        $file=$data['statement'];$hash=hash_file('sha256',$file->getRealPath());
        if(DB::table('supplier_payment_imports')->where('statement_file_sha256',$hash)->exists())
            return response()->json(['message'=>'This exact supplier payment statement has already been imported.'],409);
        $handle=fopen($file->getRealPath(),'rb');
        if($handle===false)return response()->json(['message'=>'The bank statement could not be read.'],422);
        $headers=['supplier_code','invoice_number','bank_transaction_reference','debit_amount_minor','currency_code','value_date'];
        $records=[];$seen=[];
        try{
            $actual=fgetcsv($handle);$actual=is_array($actual)?array_map(fn($v)=>strtolower(trim((string)$v)),$actual):[];
            if($actual!==$headers)return response()->json(['message'=>'CSV columns must be: '.implode(',',$headers),'required_headers'=>$headers],422);
            while(($values=fgetcsv($handle))!==false){
                if($values===[null]||$values===[])continue;
                if(count($values)!==count($headers))return response()->json(['message'=>'CSV row has an unexpected number of columns.','row'=>count($records)+2],422);
                $row=array_combine($headers,array_map(fn($v)=>trim((string)$v),$values));
                if($row['supplier_code']===''||$row['invoice_number']===''||$row['bank_transaction_reference']===''||strlen($row['bank_transaction_reference'])>191
                    ||isset($seen[$row['bank_transaction_reference']])||!preg_match('/^[1-9][0-9]{0,14}$/',$row['debit_amount_minor'])
                    ||!preg_match('/^[A-Z]{3}$/',$row['currency_code']))return response()->json(['message'=>'Invalid or duplicate supplier payment row.','row'=>count($records)+2],422);
                try{$date=$row['value_date']===''?null:\Carbon\CarbonImmutable::parse($row['value_date'])->toDateString();}
                catch(\Throwable){return response()->json(['message'=>'Invalid bank value date.','row'=>count($records)+2],422);}
                $seen[$row['bank_transaction_reference']]=true;
                $records[]=[...$row,'debit_amount_minor'=>(int)$row['debit_amount_minor'],'value_date'=>$date];
                if(count($records)>5000)return response()->json(['message'=>'A statement may contain no more than 5,000 rows.'],422);
            }
        }finally{fclose($handle);}
        if($records===[])return response()->json(['message'=>'Statement contains no supplier payment rows.'],422);
        $result=DB::transaction(function()use($data,$records,$hash,$request):array{
            $paid=0;$review=0;$rows=[];
            $batchId=DB::table('supplier_payment_imports')->insertGetId([
                'bank_account_ref'=>$data['bank_account_ref'],'statement_file_sha256'=>$hash,
                'row_count'=>count($records),'imported_by'=>$request->user()->id,'imported_at'=>now(),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            foreach($records as $record){
                $suppliers=Supplier::query()->where('supplier_code',$record['supplier_code'])->get();
                $supplier=$suppliers->count()===1?$suppliers->first():null;
                $invoice=$supplier?SupplierInvoice::query()->where('supplier_id',$supplier->id)->where('invoice_number',$record['invoice_number'])->lockForUpdate()->first():null;
                $issues=[];
                $duplicate=SupplierInvoicePayment::query()->where('bank_account_ref',$data['bank_account_ref'])
                    ->where('bank_transaction_reference',$record['bank_transaction_reference'])->exists();
                if($duplicate)$issues[]='bank_transaction_already_matched';
                if($suppliers->count()>1)$issues[]='supplier_code_ambiguous';
                elseif(!$invoice)$issues[]='supplier_invoice_not_found';
                else{
                    if(!in_array($invoice->status,['approved','partially_paid'],true))$issues[]='invoice_not_approved_or_already_paid';
                    if($invoice->currency_code!==$record['currency_code'])$issues[]='currency_mismatch';
                    if($record['debit_amount_minor']>(int)$invoice->total_minor-(int)$invoice->paid_minor)$issues[]='payment_exceeds_outstanding_balance';
                }
                $importRowId=DB::table('supplier_payment_import_rows')->insertGetId([
                    'supplier_payment_import_id'=>$batchId,'supplier_code'=>$record['supplier_code'],
                    'invoice_number'=>$record['invoice_number'],'bank_transaction_reference'=>$record['bank_transaction_reference'],
                    'currency_code'=>$record['currency_code'],'amount_minor'=>$record['debit_amount_minor'],
                    'value_date'=>$record['value_date'],'status'=>$issues?'review_required':'matched',
                    'issues'=>$issues?json_encode($issues):null,'supplier_invoice_id'=>$invoice?->id,
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                if($issues){$review++;$rows[]=['bank_transaction_reference'=>$record['bank_transaction_reference'],'status'=>'review_required','issues'=>$issues];continue;}
                $payment=SupplierInvoicePayment::query()->create([
                    'supplier_invoice_id'=>$invoice->id,'bank_account_ref'=>$data['bank_account_ref'],
                    'bank_transaction_reference'=>$record['bank_transaction_reference'],'currency_code'=>$record['currency_code'],
                    'amount_minor'=>$record['debit_amount_minor'],'value_date'=>$record['value_date'],
                    'statement_file_sha256'=>$hash,'recorded_by'=>$request->user()->id,'recorded_at'=>now(),
                ]);
                $now=now();
                $journal=\App\Models\PaymentLedgerJournal::query()->create([
                    'journal_number'=>'CH-SUPPAY-'.$payment->id,'source_type'=>'supplier_invoice_bank_payment','source_id'=>$payment->id,
                    'currency_code'=>$invoice->currency_code,'effective_at'=>$record['value_date']?\Carbon\CarbonImmutable::parse($record['value_date']):$now,
                    'recorded_at'=>$now,'status'=>'posted','metadata'=>['supplier_invoice_id'=>$invoice->id,'bank_transaction_reference'=>$record['bank_transaction_reference']],
                ]);
                $journal->postings()->createMany([
                    ['account_code'=>'supplier_accounts_payable','direction'=>'debit','amount_minor'=>$payment->amount_minor,'currency_code'=>$payment->currency_code,'created_at'=>$now],
                    ['account_code'=>'bank_cash','direction'=>'credit','amount_minor'=>$payment->amount_minor,'currency_code'=>$payment->currency_code,'created_at'=>$now],
                ]);
                DB::table('supplier_payment_import_rows')->where('id',$importRowId)->update([
                    'supplier_invoice_payment_id'=>$payment->id,'status'=>'matched','updated_at'=>now(),
                ]);
                $fromStatus=$invoice->status;
                $newPaid=(int)$invoice->paid_minor+(int)$payment->amount_minor;
                $newStatus=$newPaid===(int)$invoice->total_minor?'paid':'partially_paid';
                $invoice->update(['paid_minor'=>$newPaid,'status'=>$newStatus]);
                SupplierInvoiceEvent::query()->create(['supplier_invoice_id'=>$invoice->id,'event_type'=>'payment_matched','from_status'=>$fromStatus,'to_status'=>$newStatus,'note'=>'Matched bank transaction '.$record['bank_transaction_reference'],'actor_id'=>$request->user()->id,'created_at'=>$now]);
                $paid++;$rows[]=['bank_transaction_reference'=>$record['bank_transaction_reference'],'invoice_number'=>$invoice->invoice_number,'status'=>$invoice->status,'amount_minor'=>$payment->amount_minor];
            }
            return ['matched_count'=>$paid,'review_required_count'=>$review,'rows'=>$rows];
        },attempts:3);
        return response()->json(['result'=>$result,'notice'=>'CSV matching is evidence processing, not bank-origin authentication. Only matched rows update invoice balances and post AP/bank ledger entries. Review-required rows do not change balances.']);
    }

    public function supplierPurchaseReturns(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'status' => ['sometimes', Rule::in(['pending_review', 'approved', 'rejected'])],
        ]);
        $rows = DB::table('supplier_purchase_returns as returns')
            ->join('suppliers', 'suppliers.id', '=', 'returns.supplier_id')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'returns.purchase_order_id')
            ->leftJoin('users as reviewers', 'reviewers.id', '=', 'returns.reviewed_by')
            ->where('returns.business_id', $data['business_id'])
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('returns.status', $v))
            ->select('returns.*', 'suppliers.name as supplier_name', 'purchase_orders.po_number', 'reviewers.name as reviewer_name')
            ->withCasts(['reviewed_at' => 'immutable_datetime'])
            ->orderByDesc('returns.id')->paginate(30);
        $ids = collect($rows->items())->pluck('id');
        $items = DB::table('supplier_purchase_return_items as items')
            ->join('purchase_order_items as po_items', 'po_items.id', '=', 'items.purchase_order_item_id')
            ->join('products', 'products.id', '=', 'po_items.product_id')
            ->whereIn('items.supplier_purchase_return_id', $ids)
            ->select('items.*', 'products.name as product_name', 'products.sku as product_sku', 'po_items.product_variant_id')
            ->get()->groupBy('supplier_purchase_return_id');
        foreach ($rows->items() as $row) {
            $row->items = $items->get($row->id, collect())->values();
        }
        return response()->json($rows);
    }

    public function createSupplierPurchaseReturn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'purchase_order_id' => ['required', 'integer', 'exists:purchase_orders,id'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'exists:purchase_order_items,id', 'distinct'],
            'items.*.quantity_returned' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.batch_number' => ['nullable', 'string', 'max:100'],
            'supplier_credit_note_number' => ['nullable', 'string', 'max:120'],
        ]);
        $return = DB::transaction(function () use ($request, $data): object {
            $po = PurchaseOrder::query()->whereKey($data['purchase_order_id'])
                ->where('business_id', $data['business_id'])->lockForUpdate()->firstOrFail();
            abort_unless(in_array($po->status, ['partially_received', 'received'], true), 422,
                'Supplier returns require goods already received against the purchase order.');
            $supplier = Supplier::query()->whereKey($po->supplier_id)->where('business_id', $po->business_id)->firstOrFail();
            $total = 0;
            $lines = [];
            foreach ($data['items'] as $line) {
                $item = PurchaseOrderItem::query()->whereKey($line['purchase_order_item_id'])
                    ->where('purchase_order_id', $po->id)->lockForUpdate()->firstOrFail();
                $quantity = (int) $line['quantity_returned'];
                $reserved = (int) DB::table('supplier_purchase_return_items as items')
                    ->join('supplier_purchase_returns as returns', 'returns.id', '=', 'items.supplier_purchase_return_id')
                    ->where('items.purchase_order_item_id', $item->id)
                    ->whereIn('returns.status', ['pending_review', 'approved'])->sum('items.quantity_returned');
                abort_if($reserved + $quantity > (int) $item->received_quantity, 422,
                    'Return quantity exceeds received quantity less previously requested or approved returns.');
                if (!empty($line['batch_number'])) {
                    $batchQuery = WarehouseStockBatch::query()->where('business_id', $po->business_id)
                        ->where('warehouse_id', $po->warehouse_id)->where('product_id', $item->product_id)
                        ->where('batch_number', $line['batch_number']);
                    if ($item->product_variant_id) $batchQuery->where('product_variant_id', $item->product_variant_id);
                    else $batchQuery->whereNull('product_variant_id');
                    abort_unless($batchQuery->exists(), 422, 'The selected batch does not belong to this purchase order item.');
                }
                $unitCost = (int) $item->unit_cost_minor;
                abort_if($unitCost > 0 && $quantity > intdiv(PHP_INT_MAX, $unitCost), 422, 'Return amount is too large.');
                $lineTotal = $quantity * $unitCost;
                abort_if($total > PHP_INT_MAX - $lineTotal, 422, 'Return total is too large.');
                $total += $lineTotal;
                $lines[] = ['purchase_order_item_id' => $item->id, 'quantity_returned' => $quantity,
                    'unit_cost_minor' => $unitCost, 'line_total_minor' => $lineTotal, 'batch_number' => $line['batch_number'] ?? null];
            }
            abort_if($total < 1, 422, 'Return value must be greater than zero.');
            $id = DB::table('supplier_purchase_returns')->insertGetId([
                'business_id' => $po->business_id, 'supplier_id' => $supplier->id,
                'purchase_order_id' => $po->id, 'warehouse_id' => $po->warehouse_id,
                'return_number' => 'CH-PR-'.Str::upper((string) Str::ulid()),
                'supplier_credit_note_number' => $data['supplier_credit_note_number'] ?? null,
                'currency_code' => $po->currency_code, 'total_minor' => $total,
                'status' => 'pending_review', 'reason' => $data['reason'],
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($lines as $line) {
                DB::table('supplier_purchase_return_items')->insert($line + [
                    'supplier_purchase_return_id' => $id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            return DB::table('supplier_purchase_returns')->where('id', $id)->first();
        }, attempts: 3);
        return response()->json(['supplier_return' => $return, 'message' => 'Supplier return submitted for review. No warehouse stock or payable balance has changed.'], 201);
    }

    public function reviewSupplierPurchaseReturn(Request $request, int $supplierReturn): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $result = DB::transaction(function () use ($request, $supplierReturn, $data): array {
            $return = DB::table('supplier_purchase_returns')->where('id', $supplierReturn)->lockForUpdate()->firstOrFail();
            abort_unless($return->status === 'pending_review', 409, 'Only pending supplier returns can be reviewed.');
            abort_if((int) $return->created_by === (int) $request->user()->id, 403, 'The return submitter cannot approve their own return.');
            if ($data['decision'] === 'approved') {
                abort_if(blank($return->supplier_credit_note_number), 422, 'Supplier credit note number is required before approving a purchase return.');
                $po = PurchaseOrder::query()->whereKey($return->purchase_order_id)->lockForUpdate()->firstOrFail();
                $lines = DB::table('supplier_purchase_return_items')->where('supplier_purchase_return_id', $return->id)->get();
                foreach ($lines as $line) {
                    $item = PurchaseOrderItem::query()->whereKey($line->purchase_order_item_id)->lockForUpdate()->firstOrFail();
                    $product = Product::query()->whereKey($item->product_id)->where('business_id', $return->business_id)->lockForUpdate()->firstOrFail();
                    $quantity = (int) $line->quantity_returned;
                    if ($item->product_variant_id) {
                        $variant = ProductVariant::query()->whereKey($item->product_variant_id)->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
                        $stock = WarehouseVariantStock::query()->where('warehouse_id', $return->warehouse_id)
                            ->where('product_id', $product->id)->where('product_variant_id', $variant->id)->lockForUpdate()->firstOrFail();
                        abort_if((int) $stock->quantity < $quantity || (int) $variant->stock_quantity < $quantity, 422, 'Insufficient variant stock to dispatch the supplier return.');
                        $stock->decrement('quantity', $quantity);
                        $variant->decrement('stock_quantity', $quantity);
                    } else {
                        $stock = WarehouseStock::query()->where('warehouse_id', $return->warehouse_id)
                            ->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
                        abort_if((int) $stock->quantity < $quantity, 422, 'Insufficient warehouse stock to dispatch the supplier return.');
                        $stock->decrement('quantity', $quantity);
                    }
                    abort_if((int) $product->stock_quantity < $quantity, 422, 'Insufficient product stock to dispatch the supplier return.');
                    $before = (int) $stock->quantity + $quantity;
                    $after = $before - $quantity;
                    $productBefore = (int) $product->stock_quantity;
                    $product->decrement('stock_quantity', $quantity);
                    WarehouseMovement::query()->create([
                        'business_id' => $return->business_id, 'warehouse_id' => $return->warehouse_id,
                        'product_id' => $product->id, 'product_variant_id' => $item->product_variant_id,
                        'user_id' => $request->user()->id, 'movement_type' => 'dispatch',
                        'quantity_change' => -$quantity, 'quantity_before' => $before, 'quantity_after' => $after,
                        'reference' => $return->return_number, 'notes' => 'Supplier purchase return '.$return->return_number.'; PO '.$po->po_number,
                    ]);
                    InventoryMovement::query()->create([
                        'business_id' => $return->business_id, 'product_id' => $product->id,
                        'user_id' => $request->user()->id, 'movement_type' => 'purchase_return',
                        'quantity_change' => -$quantity, 'quantity_before' => $productBefore,
                        'quantity_after' => $productBefore - $quantity,
                        'reason' => 'Supplier return '.$return->return_number,
                    ]);
                    if ($line->batch_number) {
                        $batch = WarehouseStockBatch::query()->where('business_id', $return->business_id)
                            ->where('warehouse_id', $return->warehouse_id)->where('product_id', $product->id)
                            ->where('batch_number', $line->batch_number)->lockForUpdate()->firstOrFail();
                        abort_if((int) $batch->quantity_remaining < $quantity, 422, 'Selected batch does not have enough remaining quantity.');
                        $batch->decrement('quantity_remaining', $quantity);
                    }
                }
                $now = now();
                $journal = \App\Models\PaymentLedgerJournal::query()->firstOrCreate(
                    ['source_type' => 'supplier_purchase_return', 'source_id' => $return->id],
                    ['journal_number' => 'CH-PR-'. $return->id, 'currency_code' => $return->currency_code,
                        'effective_at' => $now, 'recorded_at' => $now, 'status' => 'posted',
                        'metadata' => ['supplier_id' => $return->supplier_id, 'purchase_order_id' => $return->purchase_order_id,
                            'supplier_credit_note_number' => $return->supplier_credit_note_number]]
                );
                if ($journal->wasRecentlyCreated) {
                    $journal->postings()->createMany([
                        ['account_code' => 'supplier_accounts_payable', 'direction' => 'debit', 'amount_minor' => $return->total_minor, 'currency_code' => $return->currency_code, 'created_at' => $now],
                        ['account_code' => 'inventory_asset', 'direction' => 'credit', 'amount_minor' => $return->total_minor, 'currency_code' => $return->currency_code, 'created_at' => $now],
                    ]);
                }
            }
            DB::table('supplier_purchase_returns')->where('id', $return->id)->update([
                'status' => $data['decision'], 'review_note' => $data['note'],
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'updated_at' => now(),
            ]);
            return ['supplier_return' => DB::table('supplier_purchase_returns')->where('id', $return->id)->first()];
        }, attempts: 3);
        return response()->json($result);
    }

    public function supplierContracts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval', 'active', 'rejected', 'terminated'])],
            'supplier_id' => ['sometimes', 'integer', 'exists:suppliers,id'],
        ]);
        $rows = DB::table('supplier_contracts as contracts')
            ->join('suppliers', 'suppliers.id', '=', 'contracts.supplier_id')
            ->leftJoin('users as approvers', 'approvers.id', '=', 'contracts.approved_by')
            ->where('contracts.business_id', $data['business_id'])
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('contracts.status', $v))
            ->when($data['supplier_id'] ?? null, fn ($q, $v) => $q->where('contracts.supplier_id', $v))
            ->select('contracts.*', 'suppliers.name as supplier_name', 'suppliers.supplier_code',
                'approvers.name as approver_name')
            ->orderBy('contracts.effective_until')->paginate(30);
        $rows->getCollection()->transform(function ($contract): array {
            $contract = (array) $contract;
            $contract['lifecycle_status'] = $contract['status'] === 'active' && $contract['effective_until'] < now()->toDateString()
                ? 'expired' : $contract['status'];
            $contract['days_until_expiry'] = $contract['status'] === 'active'
                ? now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($contract['effective_until'])->startOfDay(), false) : null;
            return $contract;
        });
        return response()->json($rows);
    }

    public function createSupplierContract(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'title' => ['required', 'string', 'max:180'],
            'currency_code' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'payment_terms' => ['required', 'string', 'max:180'],
            'delivery_commitments' => ['required', 'string', 'min:5', 'max:4000'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['required', 'date', 'after_or_equal:effective_from'],
            'notice_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'document_reference' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ]);
        $supplier = Supplier::query()->whereKey($data['supplier_id'])
            ->where('business_id', $data['business_id'])->firstOrFail();
        abort_unless($supplier->status === 'active', 422, 'Supplier must be active before a contract can be created.');
        $id = DB::table('supplier_contracts')->insertGetId([
            'business_id' => $data['business_id'], 'supplier_id' => $supplier->id,
            'contract_number' => 'CH-CON-'.Str::upper((string) Str::ulid()),
            'title' => $data['title'], 'status' => 'draft',
            'currency_code' => strtoupper($data['currency_code']), 'payment_terms' => $data['payment_terms'],
            'delivery_commitments' => $data['delivery_commitments'],
            'effective_from' => $data['effective_from'], 'effective_until' => $data['effective_until'],
            'notice_days' => $data['notice_days'] ?? 30,
            'document_reference' => $data['document_reference'] ?? null, 'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return response()->json(['contract' => DB::table('supplier_contracts')->where('id', $id)->first()], 201);
    }

    public function submitSupplierContract(Request $request, int $contractId): JsonResponse
    {
        $contract = DB::table('supplier_contracts')->where('id', $contractId)->first();
        abort_unless($contract, 404);
        abort_unless($contract->status === 'draft', 409, 'Only draft contracts can be submitted.');
        abort_if((int) $contract->created_by !== (int) $request->user()->id, 403, 'Only the contract creator can submit this draft.');
        DB::table('supplier_contracts')->where('id', $contractId)->update([
            'status' => 'pending_approval', 'submitted_by' => $request->user()->id,
            'submitted_at' => now(), 'updated_at' => now(),
        ]);
        return response()->json(['contract' => DB::table('supplier_contracts')->where('id', $contractId)->first()]);
    }

    public function reviewSupplierContract(Request $request, int $contractId): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $contract = DB::transaction(function () use ($request, $contractId, $data): object {
            $contract = DB::table('supplier_contracts')->where('id', $contractId)->lockForUpdate()->firstOrFail();
            abort_unless($contract->status === 'pending_approval', 409, 'Only submitted contracts can be reviewed.');
            abort_if((int) $contract->submitted_by === (int) $request->user()->id, 403, 'The contract submitter cannot approve their own contract.');
            abort_if($data['decision'] === 'approved' && $contract->effective_until < now()->toDateString(), 422, 'An expired contract cannot be activated.');
            DB::table('supplier_contracts')->where('id', $contractId)->update([
                'status' => $data['decision'] === 'approved' ? 'active' : 'rejected',
                'approved_by' => $request->user()->id, 'approved_at' => now(),
                'approval_note' => $data['note'], 'updated_at' => now(),
            ]);
            return DB::table('supplier_contracts')->where('id', $contractId)->first();
        }, attempts: 3);
        return response()->json(['contract' => $contract]);
    }

    public function terminateSupplierContract(Request $request, int $contractId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        $contract = DB::table('supplier_contracts')->where('id', $contractId)->firstOrFail();
        abort_unless($contract->status === 'active', 409, 'Only active contracts can be terminated.');
        DB::table('supplier_contracts')->where('id', $contractId)->update([
            'status' => 'terminated', 'terminated_at' => now(),
            'approval_note' => trim(($contract->approval_note ?? '')."\nTermination: ".$data['reason']),
            'updated_at' => now(),
        ]);
        return response()->json(['contract' => DB::table('supplier_contracts')->where('id', $contractId)->first()]);
    }

    public function supplierProcurementAnalytics(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
        ]);
        $businessId = (int) $data['business_id'];

        $supplierStatuses = Supplier::query()->where('business_id', $businessId)
            ->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $purchaseOrderStatuses = PurchaseOrder::query()->where('business_id', $businessId)
            ->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $invoiceTotals = SupplierInvoice::query()->where('business_id', $businessId)
            ->whereIn('status', ['approved', 'partially_paid', 'paid'])
            ->select('currency_code')
            ->selectRaw('SUM(total_minor) as invoiced_minor')
            ->selectRaw('SUM(paid_minor) as paid_minor')
            ->selectRaw('SUM(CASE WHEN total_minor > paid_minor THEN total_minor - paid_minor ELSE 0 END) as outstanding_minor')
            ->groupBy('currency_code')->orderBy('currency_code')->get();

        $monthlyPurchases = DB::table('supplier_invoices')
            ->where('business_id', $businessId)
            ->whereIn('status', ['approved', 'partially_paid', 'paid'])
            ->whereDate('invoice_date', '>=', now()->subMonths(5)->startOfMonth()->toDateString())
            ->get(['invoice_date', 'currency_code', 'total_minor', 'paid_minor'])
            ->groupBy(fn ($invoice): string => \Illuminate\Support\Carbon::parse($invoice->invoice_date)->format('Y-m').':'.$invoice->currency_code)
            ->map(function ($rows): array {
                $first = $rows->first();
                return [
                    'month' => \Illuminate\Support\Carbon::parse($first->invoice_date)->format('Y-m'),
                    'currency_code' => $first->currency_code,
                    'invoiced_minor' => (int) $rows->sum('total_minor'),
                    'paid_minor' => (int) $rows->sum('paid_minor'),
                ];
            })->sortBy(fn (array $row): string => $row['month'].'-'.$row['currency_code'])->values();

        $qualityStatuses = DB::table('supplier_quality_claims')->where('business_id', $businessId)
            ->select('status')->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(quantity_affected) as affected_quantity')
            ->groupBy('status')->get();

        $returnStatuses = DB::table('supplier_purchase_returns')->where('business_id', $businessId)
            ->select('status')->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(total_minor) as total_minor')
            ->groupBy('status')->get();

        $overdueInvoices = SupplierInvoice::query()->where('business_id', $businessId)
            ->whereIn('status', ['approved', 'partially_paid'])
            ->whereNotNull('due_date')->whereDate('due_date', '<', today())
            ->select('currency_code')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('SUM(CASE WHEN total_minor > paid_minor THEN total_minor - paid_minor ELSE 0 END) as overdue_minor')
            ->groupBy('currency_code')->orderBy('currency_code')->get();

        return response()->json([
            'summary' => [
                'supplier_count' => (int) $supplierStatuses->sum(),
                'active_suppliers' => (int) ($supplierStatuses['active'] ?? 0),
                'pending_suppliers' => (int) ($supplierStatuses['pending_review'] ?? 0),
                'suspended_suppliers' => (int) ($supplierStatuses['suspended'] ?? 0),
                'purchase_order_count' => (int) $purchaseOrderStatuses->sum(),
                'open_purchase_orders' => (int) ($purchaseOrderStatuses['draft'] ?? 0) + (int) ($purchaseOrderStatuses['approved'] ?? 0) + (int) ($purchaseOrderStatuses['partially_received'] ?? 0),
                'received_purchase_orders' => (int) ($purchaseOrderStatuses['received'] ?? 0),
                'cancelled_purchase_orders' => (int) ($purchaseOrderStatuses['cancelled'] ?? 0),
                'quality_claim_count' => (int) $qualityStatuses->sum('total'),
                'open_quality_claims' => (int) $qualityStatuses->whereIn('status', ['pending_review', 'approved'])->sum('total'),
                'approved_return_count' => (int) $returnStatuses->where('status', 'approved')->sum('total'),
            ],
            'invoice_totals_by_currency' => $invoiceTotals,
            'overdue_by_currency' => $overdueInvoices,
            'monthly_invoices' => $monthlyPurchases,
            'supplier_statuses' => $supplierStatuses,
            'purchase_order_statuses' => $purchaseOrderStatuses,
            'quality_claim_statuses' => $qualityStatuses,
            'return_statuses' => $returnStatuses,
            'currency_note' => 'Amounts remain grouped by currency. No cross-currency conversion or combined total is calculated.',
        ]);
    }

    public function supplierPerformanceScorecard(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
        ]);
        $suppliers = Supplier::query()->where('business_id', $data['business_id'])
            ->orderBy('name')->get(['id', 'supplier_code', 'name', 'status']);
        $scorecards = $suppliers->map(function (Supplier $supplier): array {
            $orders = PurchaseOrder::query()->where('supplier_id', $supplier->id);
            $orderCount = (clone $orders)->count();
            $receivedOrders = (clone $orders)->whereIn('status', ['partially_received', 'received'])->count();
            $scheduledReceivedOrders = (clone $orders)->whereIn('status', ['partially_received', 'received'])->whereNotNull('expected_at')->count();
            $onTimeOrders = (clone $orders)->whereIn('status', ['partially_received', 'received'])
                ->whereNotNull('expected_at')
                ->whereHas('receipts', fn ($q) => $q->whereColumn('received_at', '<=', 'purchase_orders.expected_at'))
                ->count();
            $receivedQuantity = (int) DB::table('purchase_order_items')
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                ->where('purchase_orders.supplier_id', $supplier->id)
                ->sum('purchase_order_items.received_quantity');
            $claimedQuantity = (int) DB::table('supplier_quality_claims')
                ->where('supplier_id', $supplier->id)->whereIn('status', ['pending_review', 'approved', 'resolved'])
                ->sum('quantity_affected');
            $returnedQuantity = (int) DB::table('supplier_purchase_return_items as items')
                ->join('supplier_purchase_returns as returns', 'returns.id', '=', 'items.supplier_purchase_return_id')
                ->where('returns.supplier_id', $supplier->id)->where('returns.status', 'approved')
                ->sum('items.quantity_returned');
            $deliveryRate = $scheduledReceivedOrders > 0
                ? min(100, round(($onTimeOrders / $scheduledReceivedOrders) * 100, 1)) : null;
            $qualityRate = $receivedQuantity > 0
                ? max(0, round((1 - min(1, $claimedQuantity / $receivedQuantity)) * 100, 1)) : null;
            $returnRate = $receivedQuantity > 0
                ? round(min(1, $returnedQuantity / $receivedQuantity) * 100, 1) : null;
            $returnPerformance = $returnRate !== null ? 100 - $returnRate : null;
            $available = array_values(array_filter([$deliveryRate, $qualityRate, $returnPerformance], fn ($v) => $v !== null));
            $score = count($available) ? round(array_sum($available) / count($available), 1) : null;
            return [
                'supplier_id' => $supplier->id, 'supplier_code' => $supplier->supplier_code,
                'supplier_name' => $supplier->name, 'supplier_status' => $supplier->status,
                'purchase_order_count' => $orderCount, 'received_order_count' => $receivedOrders,
                'on_time_order_count' => $onTimeOrders, 'received_quantity' => $receivedQuantity,
                'claimed_quantity' => $claimedQuantity, 'returned_quantity' => $returnedQuantity,
                'on_time_delivery_rate' => $deliveryRate, 'quality_acceptance_rate' => $qualityRate,
                'return_rate' => $returnRate, 'performance_score' => $score,
                'score_basis' => 'Equal-weight average of available delivery, quality and return metrics; missing metrics are excluded.',
            ];
        })->sortBy(fn ($row) => $row['performance_score'] ?? -1, SORT_REGULAR, true)->values();
        return response()->json(['scorecards' => $scorecards]);
    }

    public function supplierQualityClaims(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'status' => ['sometimes', Rule::in(['pending_review', 'approved', 'rejected', 'resolved'])],
        ]);
        $rows = DB::table('supplier_quality_claims as claims')
            ->join('suppliers', 'suppliers.id', '=', 'claims.supplier_id')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'claims.purchase_order_id')
            ->join('purchase_order_items as items', 'items.id', '=', 'claims.purchase_order_item_id')
            ->join('products', 'products.id', '=', 'items.product_id')
            ->leftJoin('users as reviewers', 'reviewers.id', '=', 'claims.reviewed_by')
            ->where('claims.business_id', $data['business_id'])
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('claims.status', $v))
            ->select('claims.*', 'suppliers.name as supplier_name', 'purchase_orders.po_number',
                'products.name as product_name', 'products.sku as product_sku', 'reviewers.name as reviewer_name')
            ->orderByDesc('claims.id')->paginate(30);
        return response()->json($rows);
    }

    public function createSupplierQualityClaim(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'purchase_order_id' => ['required', 'integer', 'exists:purchase_orders,id'],
            'purchase_order_item_id' => ['required', 'integer', 'exists:purchase_order_items,id'],
            'supplier_purchase_return_id' => ['nullable', 'integer', 'exists:supplier_purchase_returns,id'],
            'claim_type' => ['required', Rule::in(['defective', 'wrong_item', 'short_shipment', 'quality_mismatch', 'damaged_packaging', 'documentation'])],
            'severity' => ['required', Rule::in(['low', 'medium', 'high', 'critical'])],
            'quantity_affected' => ['required', 'integer', 'min:1', 'max:1000000'],
            'batch_number' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'min:10', 'max:3000'],
            'evidence_reference' => ['nullable', 'string', 'max:2000'],
            'requested_resolution' => ['required', Rule::in(['replacement', 'credit_note', 'supplier_return', 'investigation'])],
        ]);
        $claim = DB::transaction(function () use ($request, $data): object {
            $po = PurchaseOrder::query()->whereKey($data['purchase_order_id'])
                ->where('business_id', $data['business_id'])->lockForUpdate()->firstOrFail();
            $item = PurchaseOrderItem::query()->whereKey($data['purchase_order_item_id'])
                ->where('purchase_order_id', $po->id)->lockForUpdate()->firstOrFail();
            abort_if((int) $item->received_quantity < (int) $data['quantity_affected'], 422,
                'Claim quantity cannot exceed the quantity received on this purchase order line.');
            if (!empty($data['supplier_purchase_return_id'])) {
                $return = DB::table('supplier_purchase_returns')->where('id', $data['supplier_purchase_return_id'])
                    ->where('business_id', $po->business_id)->where('purchase_order_id', $po->id)
                    ->where('supplier_id', $po->supplier_id)->first();
                abort_unless($return, 422, 'The linked supplier return must belong to this supplier and purchase order.');
            }
            $openQuantity = (int) DB::table('supplier_quality_claims')
                ->where('purchase_order_item_id', $item->id)
                ->whereIn('status', ['pending_review', 'approved'])
                ->sum('quantity_affected');
            abort_if($openQuantity + (int) $data['quantity_affected'] > (int) $item->received_quantity, 422,
                'Open claim quantities exceed the received quantity for this purchase order line.');
            $id = DB::table('supplier_quality_claims')->insertGetId([
                'business_id' => $po->business_id, 'supplier_id' => $po->supplier_id,
                'purchase_order_id' => $po->id, 'purchase_order_item_id' => $item->id,
                'supplier_purchase_return_id' => $data['supplier_purchase_return_id'] ?? null,
                'claim_number' => 'CH-QC-'.Str::upper((string) Str::ulid()),
                'claim_type' => $data['claim_type'], 'severity' => $data['severity'],
                'quantity_affected' => $data['quantity_affected'], 'batch_number' => $data['batch_number'] ?? null,
                'description' => $data['description'], 'evidence_reference' => $data['evidence_reference'] ?? null,
                'requested_resolution' => $data['requested_resolution'], 'status' => 'pending_review',
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return DB::table('supplier_quality_claims')->where('id', $id)->first();
        }, attempts: 3);
        return response()->json(['claim' => $claim, 'message' => 'Supplier quality claim submitted. It does not change stock, supplier payable or accounting balances.'], 201);
    }

    public function reviewSupplierQualityClaim(Request $request, int $claimId): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'approved_resolution' => ['required_if:decision,approved', Rule::in(['replacement', 'credit_note', 'supplier_return', 'investigation'])],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $claim = DB::transaction(function () use ($request, $claimId, $data): object {
            $claim = DB::table('supplier_quality_claims')->where('id', $claimId)->lockForUpdate()->firstOrFail();
            abort_unless($claim->status === 'pending_review', 409, 'Only pending supplier quality claims can be reviewed.');
            abort_if((int) $claim->created_by === (int) $request->user()->id, 403, 'The claim submitter cannot approve their own claim.');
            DB::table('supplier_quality_claims')->where('id', $claimId)->update([
                'status' => $data['decision'], 'approved_resolution' => $data['decision'] === 'approved' ? $data['approved_resolution'] : null,
                'review_note' => $data['note'], 'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(), 'updated_at' => now(),
            ]);
            return DB::table('supplier_quality_claims')->where('id', $claimId)->first();
        }, attempts: 3);
        return response()->json(['claim' => $claim, 'message' => 'Claim review saved. Approval alone does not post a credit note or move inventory.']);
    }

    public function resolveSupplierQualityClaim(Request $request, int $claimId): JsonResponse
    {
        $data = $request->validate([
            'supplier_case_reference' => ['nullable', 'string', 'max:120'],
            'supplier_credit_note_number' => ['nullable', 'string', 'max:120'],
            'resolution_note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $claim = DB::transaction(function () use ($request, $claimId, $data): object {
            $claim = DB::table('supplier_quality_claims')->where('id', $claimId)->lockForUpdate()->firstOrFail();
            abort_unless($claim->status === 'approved', 409, 'Only approved claims can be resolved.');
            if ($claim->approved_resolution === 'credit_note') {
                abort_if(blank($data['supplier_credit_note_number'] ?? null), 422, 'Supplier credit note number is required for this resolution.');
            }
            if ($claim->approved_resolution === 'replacement') {
                abort_if(blank($data['supplier_case_reference'] ?? null), 422, 'Supplier replacement reference is required for this resolution.');
            }
            DB::table('supplier_quality_claims')->where('id', $claimId)->update([
                'status' => 'resolved', 'supplier_case_reference' => $data['supplier_case_reference'] ?? null,
                'supplier_credit_note_number' => $data['supplier_credit_note_number'] ?? null,
                'review_note' => trim(($claim->review_note ?? '')."\nResolution: ".$data['resolution_note']),
                'resolved_at' => now(), 'updated_at' => now(),
            ]);
            return DB::table('supplier_quality_claims')->where('id', $claimId)->first();
        }, attempts: 3);
        return response()->json(['claim' => $claim, 'message' => 'Supplier claim marked resolved with evidence reference. Any financial credit or replacement stock must be recorded through its dedicated purchase return or goods receipt workflow.']);
    }

    public function receiveGoods(Request $request,PurchaseOrder $purchaseOrder):JsonResponse
    {
        $data=$request->validate([
            'supplier_delivery_reference'=>['nullable','string','max:120'],
            'notes'=>['nullable','string','max:2000'],
            'items'=>['required','array','min:1','max:200'],
            'items.*.purchase_order_item_id'=>['required','integer','exists:purchase_order_items,id','distinct'],
            'items.*.quantity_received'=>['required','integer','min:1','max:1000000'],
            'items.*.batch_number'=>['nullable','string','max:100'],
            'items.*.expiry_date'=>['nullable','date'],
        ]);
        $receipt=DB::transaction(function()use($request,$purchaseOrder,$data):GoodsReceipt{
            $po=PurchaseOrder::query()->whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($po->status,['approved','partially_received'],true),409,'Only approved purchase orders can receive goods.');
            $warehouse=Warehouse::query()->whereKey($po->warehouse_id)->where('business_id',$po->business_id)->where('is_active',true)->firstOrFail();
            $receipt=GoodsReceipt::query()->create([
                'purchase_order_id'=>$po->id,'warehouse_id'=>$warehouse->id,
                'receipt_number'=>'CH-GRN-'.Str::upper((string)Str::ulid()),
                'supplier_delivery_reference'=>$data['supplier_delivery_reference']??null,
                'received_by'=>$request->user()->id,'received_at'=>now(),'notes'=>$data['notes']??null,
            ]);
            foreach($data['items'] as $line){
                $item=PurchaseOrderItem::query()->whereKey($line['purchase_order_item_id'])->where('purchase_order_id',$po->id)->lockForUpdate()->firstOrFail();
                $qty=(int)$line['quantity_received'];
                abort_if($item->received_quantity+$qty>$item->ordered_quantity,422,'Received quantity cannot exceed the ordered quantity.');
                $product=Product::query()->whereKey($item->product_id)->lockForUpdate()->firstOrFail();
                $receipt->items()->create([
                    'purchase_order_item_id'=>$item->id,'quantity_received'=>$qty,
                    'batch_number'=>$line['batch_number']??null,'expiry_date'=>$line['expiry_date']??null,
                ]);
                if($item->product_variant_id){
                    $variant=ProductVariant::query()->whereKey($item->product_variant_id)->lockForUpdate()->firstOrFail();
                    $stock=WarehouseVariantStock::query()->firstOrCreate(['warehouse_id'=>$warehouse->id,'product_id'=>$product->id,'product_variant_id'=>$variant->id],['quantity'=>0]);
                    $stock=WarehouseVariantStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
                    $variantAfter=(int)$variant->stock_quantity+$qty;
                    abort_if($variantAfter>4294967295,422,'Variant stock quantity exceeds the supported range.');
                    $variant->update(['stock_quantity'=>$variantAfter]);
                }else{
                    $stock=WarehouseStock::query()->firstOrCreate(['warehouse_id'=>$warehouse->id,'product_id'=>$product->id],['quantity'=>0]);
                    $stock=WarehouseStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
                }
                $before=(int)$stock->quantity;$after=$before+$qty;
                abort_if($after>4294967295,422,'Warehouse stock quantity exceeds the supported range.');
                $stock->update(['quantity'=>$after]);
                $productBefore=(int)$product->stock_quantity;
                abort_if($productBefore+$qty>4294967295,422,'Product stock quantity exceeds the supported range.');
                $product->update(['stock_quantity'=>$productBefore+$qty]);
                WarehouseMovement::query()->create([
                    'business_id'=>$po->business_id,'warehouse_id'=>$warehouse->id,'product_id'=>$product->id,
                    'product_variant_id'=>$item->product_variant_id,'user_id'=>$request->user()->id,
                    'movement_type'=>'receive','quantity_change'=>$qty,'quantity_before'=>$before,'quantity_after'=>$after,
                    'reference'=>$receipt->receipt_number,'notes'=>'Goods received against '.$po->po_number,
                ]);
                InventoryMovement::query()->create([
                    'business_id'=>$po->business_id,'product_id'=>$product->id,'user_id'=>$request->user()->id,
                    'movement_type'=>'purchase_receive','quantity_change'=>$qty,'quantity_before'=>$productBefore,
                    'quantity_after'=>$productBefore+$qty,'reason'=>'Goods receipt '.$receipt->receipt_number,
                ]);
                if(!empty($line['batch_number'])){
                    WarehouseStockBatch::query()->create([
                        'business_id'=>$po->business_id,'warehouse_id'=>$warehouse->id,'product_id'=>$product->id,
                        'product_variant_id'=>$item->product_variant_id,'batch_number'=>$line['batch_number'],'expiry_date'=>$line['expiry_date']??null,
                        'quantity_received'=>$qty,'quantity_remaining'=>$qty,'received_at'=>now(),
                    ]);
                }
                $item->update(['received_quantity'=>$item->received_quantity+$qty]);
            }
            $po->refresh();
            $remaining=$po->items()->whereColumn('received_quantity','<','ordered_quantity')->exists();
            $po->update(['status'=>$remaining?'partially_received':'received']);
            return $receipt->load(['items.purchaseOrderItem.product','items.purchaseOrderItem.variant','purchaseOrder.supplier']);
        });
        return response()->json(['goods_receipt'=>$receipt,'message'=>'Goods receipt posted to warehouse stock and movement history. This does not create a supplier invoice or authorize payment.'],201);
    }


    public function supplierComplianceRisk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
        ]);
        $today = now()->toDateString();
        $soon = now()->addDays(30)->toDateString();
        $suppliers = DB::table('suppliers')->where('business_id', $data['business_id'])
            ->orderBy('name')->get(['id', 'supplier_code', 'name']);
        $riskRows = $suppliers->map(function ($supplier) use ($today, $soon, $data): array {
            $counts = DB::table('supplier_compliance_documents')->where('supplier_id', $supplier->id)
                ->where('business_id', $data['business_id'])
                ->selectRaw("SUM(status = 'approved' AND expires_at < ?) as expired", [$today])
                ->selectRaw("SUM(status = 'approved' AND expires_at >= ? AND expires_at <= ?) as expiring_soon", [$today, $soon])
                ->selectRaw("SUM(status = 'pending_review') as pending_review")
                ->selectRaw("SUM(status = 'rejected') as rejected")
                ->first();
            $expired = (int) ($counts->expired ?? 0);
            $expiring = (int) ($counts->expiring_soon ?? 0);
            $pending = (int) ($counts->pending_review ?? 0);
            $rejected = (int) ($counts->rejected ?? 0);
            $score = min(100, $expired * 40 + $expiring * 15 + $rejected * 10 + $pending * 5);
            return [
                'supplier_id' => $supplier->id, 'supplier_code' => $supplier->supplier_code,
                'supplier_name' => $supplier->name, 'expired' => $expired,
                'expiring_soon' => $expiring, 'pending_review' => $pending,
                'rejected' => $rejected, 'risk_score' => $score,
                'risk_level' => $score >= 60 ? 'critical' : ($score >= 30 ? 'high' : ($score > 0 ? 'medium' : 'low')),
            ];
        })->sortByDesc('risk_score')->values();
        return response()->json([
            'summary' => [
                'critical' => $riskRows->where('risk_level', 'critical')->count(),
                'high' => $riskRows->where('risk_level', 'high')->count(),
                'medium' => $riskRows->where('risk_level', 'medium')->count(),
                'low' => $riskRows->where('risk_level', 'low')->count(),
                'expired_documents' => $riskRows->sum('expired'),
                'expiring_soon_documents' => $riskRows->sum('expiring_soon'),
                'pending_reviews' => $riskRows->sum('pending_review'),
            ],
            'suppliers' => $riskRows,
            'reminders' => DB::table('supplier_compliance_documents as documents')
                ->join('suppliers', 'suppliers.id', '=', 'documents.supplier_id')
                ->where('documents.business_id', $data['business_id'])
                ->where('documents.status', 'approved')
                ->whereNotNull('documents.expires_at')
                ->whereDate('documents.expires_at', '<=', $soon)
                ->orderBy('documents.expires_at')
                ->limit(100)
                ->get(['documents.id', 'documents.document_number', 'documents.title', 'documents.document_type',
                    'documents.expires_at', 'suppliers.name as supplier_name', 'suppliers.supplier_code']),
        ]);
    }

    public function supplierComplianceDocuments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'supplier_id' => ['sometimes', 'integer', 'exists:suppliers,id'],
            'status' => ['sometimes', Rule::in(['pending_review', 'approved', 'rejected'])],
            'expiry' => ['sometimes', Rule::in(['all', 'expired', 'expiring_soon'])],
        ]);
        $today = now()->toDateString();
        $soon = now()->addDays(30)->toDateString();
        $query = DB::table('supplier_compliance_documents as documents')
            ->join('suppliers', 'suppliers.id', '=', 'documents.supplier_id')
            ->leftJoin('users as uploaders', 'uploaders.id', '=', 'documents.uploaded_by')
            ->leftJoin('users as reviewers', 'reviewers.id', '=', 'documents.reviewed_by')
            ->leftJoin('supplier_compliance_documents as previous_documents', 'previous_documents.id', '=', 'documents.supersedes_document_id')
            ->where('documents.business_id', $data['business_id'])
            ->when($data['supplier_id'] ?? null, fn ($q, $v) => $q->where('documents.supplier_id', $v))
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('documents.status', $v))
            ->when(($data['expiry'] ?? 'all') === 'expired', fn ($q) => $q->whereNotNull('documents.expires_at')->whereDate('documents.expires_at', '<', $today))
            ->when(($data['expiry'] ?? 'all') === 'expiring_soon', fn ($q) => $q->whereNotNull('documents.expires_at')->whereDate('documents.expires_at', '>=', $today)->whereDate('documents.expires_at', '<=', $soon))
            ->select('documents.id', 'documents.document_number', 'documents.document_type', 'documents.title',
                'documents.issuing_country', 'documents.issuing_authority', 'documents.issued_at', 'documents.expires_at',
                'documents.status', 'documents.submitter_note', 'documents.review_note', 'documents.original_filename',
                'documents.file_size', 'documents.uploaded_by', 'documents.reviewed_by', 'documents.reviewed_at',
                'documents.supplier_id', 'documents.supersedes_document_id', 'previous_documents.document_number as supersedes_document_number', 'suppliers.name as supplier_name', 'suppliers.supplier_code',
                'uploaders.name as uploader_name', 'reviewers.name as reviewer_name')
            ->orderByRaw('CASE WHEN documents.expires_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('documents.expires_at')->orderByDesc('documents.id')->paginate(50);
        $summary = DB::table('supplier_compliance_documents')->where('business_id', $data['business_id'])
            ->selectRaw("SUM(status = 'pending_review') as pending_review")
            ->selectRaw("SUM(status = 'approved' AND expires_at < ?) as expired", [$today])
            ->selectRaw("SUM(status = 'approved' AND expires_at >= ? AND expires_at <= ?) as expiring_soon", [$today, $soon])
            ->first();
        return response()->json(['documents' => $query, 'summary' => $summary]);
    }

    public function uploadSupplierComplianceDocument(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'supersedes_document_id' => ['nullable', 'integer', 'exists:supplier_compliance_documents,id'],
            'document_type' => ['required', Rule::in(['business_license', 'tax_certificate', 'bank_verification', 'factory_audit', 'iso_certificate', 'export_license', 'other'])],
            'title' => ['required', 'string', 'max:180'],
            'issuing_country' => ['nullable', 'regex:/^[A-Za-z]{2}$/'],
            'issuing_authority' => ['nullable', 'string', 'max:180'],
            'issued_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after_or_equal:issued_at'],
            'submitter_note' => ['nullable', 'string', 'max:2000'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $supplier = Supplier::query()->whereKey($data['supplier_id'])->where('business_id', $data['business_id'])->firstOrFail();
        $previousDocument = null;
        if (!empty($data['supersedes_document_id'])) {
            $previousDocument = DB::table('supplier_compliance_documents')->where('id', $data['supersedes_document_id'])
                ->where('business_id', $supplier->business_id)->where('supplier_id', $supplier->id)
                ->where('document_type', $data['document_type'])->where('status', 'approved')->first();
            abort_if(!$previousDocument, 422, 'A renewal must reference an approved document of the same supplier and type.');
            abort_if(DB::table('supplier_compliance_documents')->where('supersedes_document_id', $previousDocument->id)->exists(), 422, 'The selected document already has a renewal linked to it.');
        }
        $file = $request->file('file');
        $path = $file->store('supplier-compliance/'.$supplier->business_id.'/'.$supplier->id, 'local');
        try {
            $id = DB::table('supplier_compliance_documents')->insertGetId([
                'business_id' => $supplier->business_id, 'supplier_id' => $supplier->id,
                'supersedes_document_id' => $previousDocument?->id,
                'document_number' => 'CH-SDOC-'.Str::upper((string) Str::ulid()),
                'document_type' => $data['document_type'], 'title' => $data['title'],
                'issuing_country' => isset($data['issuing_country']) ? strtoupper($data['issuing_country']) : null,
                'issuing_authority' => $data['issuing_authority'] ?? null,
                'issued_at' => $data['issued_at'] ?? null, 'expires_at' => $data['expires_at'] ?? null,
                'file_path' => $path, 'original_filename' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream', 'file_size' => $file->getSize(),
                'status' => 'pending_review', 'submitter_note' => $data['submitter_note'] ?? null,
                'uploaded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
            throw $exception;
        }
        return response()->json(['document_id' => $id, 'status' => 'pending_review', 'message' => 'Document stored privately and submitted for independent verification.'], 201);
    }

    public function reviewSupplierComplianceDocument(Request $request, int $documentId): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $document = DB::transaction(function () use ($request, $documentId, $data): object {
            $document = DB::table('supplier_compliance_documents')->where('id', $documentId)->lockForUpdate()->firstOrFail();
            abort_unless($document->status === 'pending_review', 409, 'Only pending documents can be reviewed.');
            abort_if((int) $document->uploaded_by === (int) $request->user()->id, 403, 'The uploader cannot review their own document.');
            DB::table('supplier_compliance_documents')->where('id', $documentId)->update([
                'status' => $data['decision'], 'review_note' => $data['note'],
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'updated_at' => now(),
            ]);
            return DB::table('supplier_compliance_documents')->where('id', $documentId)->first();
        }, attempts: 3);
        return response()->json(['document' => $document, 'message' => 'Supplier compliance document review saved.']);
    }

    public function downloadSupplierComplianceDocument(Request $request, int $documentId)
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        $document = DB::table('supplier_compliance_documents')->where('id', $documentId)->firstOrFail();
        abort_unless(\Illuminate\Support\Facades\Storage::disk('local')->exists($document->file_path), 404);
        return \Illuminate\Support\Facades\Storage::disk('local')->download($document->file_path, $document->original_filename);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminSupplierInvoiceApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role=Role::query()->firstOrCreate(['code'=>'super_admin'],['name'=>'Super Admin','guard_name'=>'web','is_system'=>true]);
        $user=User::factory()->create();$user->roles()->attach($role->id);return $user;
    }

    private function receivedOrder(User $creator,User $approver,int $received=5): array
    {
        $now=now();
        $business=DB::table('businesses')->insertGetId(['name'=>'Invoice Seller','slug'=>'invoice-seller-'.uniqid(),'business_type'=>'seller','status'=>'active','created_at'=>$now,'updated_at'=>$now]);
        $warehouse=DB::table('warehouses')->insertGetId(['business_id'=>$business,'name'=>'Invoice Warehouse','code'=>'INV-WH','is_active'=>true,'created_at'=>$now,'updated_at'=>$now]);
        $product=DB::table('products')->insertGetId(['business_id'=>$business,'name'=>'Invoice Product','slug'=>'invoice-product-'.uniqid(),'sku'=>'INV-'.strtoupper(uniqid()),'currency_code'=>'USD','price'=>20,'stock_quantity'=>0,'minimum_order_quantity'=>1,'status'=>'active','is_featured'=>false,'created_at'=>$now,'updated_at'=>$now]);
        $supplier=DB::table('suppliers')->insertGetId(['business_id'=>$business,'supplier_code'=>'INV-SUP','name'=>'Invoice Supplier','status'=>'active','created_at'=>$now,'updated_at'=>$now]);
        $created=$this->actingAs($creator,'sanctum')->postJson('/api/v1/admin/access/purchase-orders',[
            'business_id'=>$business,'supplier_id'=>$supplier,'warehouse_id'=>$warehouse,'currency_code'=>'USD',
            'items'=>[['product_id'=>$product,'ordered_quantity'=>8,'unit_cost_minor'=>1250]],
        ])->assertCreated();
        $poId=$created->json('purchase_order.id');$itemId=$created->json('purchase_order.items.0.id');
        $this->actingAs($approver,'sanctum')->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/approve',['note'=>'Purchase approved by independent reviewer.'])->assertOk();
        $this->actingAs($approver,'sanctum')->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/goods-receipts',[
            'items'=>[['purchase_order_item_id'=>$itemId,'quantity_received'=>$received]],
        ])->assertCreated();
        return compact('business','supplier','warehouse','product','poId','itemId');
    }

    private function invoice(User $creator,array $f,int $quantity=5)
    {
        return $this->actingAs($creator,'sanctum')->postJson('/api/v1/admin/access/supplier-invoices',[
            'business_id'=>$f['business'],'purchase_order_id'=>$f['poId'],'invoice_number'=>'SUP-INV-100',
            'invoice_date'=>now()->toDateString(),'due_date'=>now()->addDays(30)->toDateString(),
            'items'=>[['purchase_order_item_id'=>$f['itemId'],'quantity_invoiced'=>$quantity]],
        ]);
    }

    public function test_invoice_requires_received_quantity_and_posts_three_way_matched_payable(): void
    {
        $creator=$this->admin();$approver=$this->admin();$f=$this->receivedOrder($creator,$approver,3);
        $this->invoice($creator,$f,4)->assertUnprocessable();
        $response=$this->invoice($creator,$f,3)->assertCreated()->assertJsonPath('invoice.total_minor',3750);
        $invoiceId=$response->json('invoice.id');
        $this->actingAs($approver,'sanctum')->postJson('/api/v1/admin/access/supplier-invoices/'.$invoiceId.'/review',[
            'decision'=>'approved','note'=>'Invoice quantity and purchase order verified.',
        ])->assertOk()->assertJsonPath('invoice.status','approved');
        $this->assertDatabaseHas('payment_ledger_journals',['source_type'=>'supplier_invoice_approval','source_id'=>$invoiceId,'status'=>'posted']);
        $this->assertDatabaseHas('payment_ledger_postings',['account_code'=>'inventory_asset','direction'=>'debit','amount_minor'=>3750,'currency_code'=>'USD']);
        $this->assertDatabaseHas('payment_ledger_postings',['account_code'=>'supplier_accounts_payable','direction'=>'credit','amount_minor'=>3750,'currency_code'=>'USD']);
        $this->assertDatabaseHas('inventory_cost_layers',[
            'supplier_invoice_id'=>$invoiceId,'quantity_received'=>3,'quantity_remaining'=>3,
            'unit_cost_minor'=>1250,'remaining_value_minor'=>3750,'currency_code'=>'USD',
        ]);
        $this->actingAs($approver,'sanctum')->getJson('/api/v1/admin/access/inventory-valuation?business_id='.$f['business'])
            ->assertOk()->assertJsonPath('inventory.data.0.costed_value_minor',3750)
            ->assertJsonPath('inventory.data.0.valuation_status','quantity_aligned');
    }

    public function test_supplier_invoice_can_be_paid_in_partial_bank_matched_installments(): void
    {
        $creator=$this->admin();$approver=$this->admin();$f=$this->receivedOrder($creator,$approver,5);
        $invoice=$this->invoice($creator,$f,5)->assertCreated()->json('invoice');
        $id=$invoice['id'];
        $this->actingAs($approver,'sanctum')->postJson('/api/v1/admin/access/supplier-invoices/'.$id.'/review',[
            'decision'=>'approved','note'=>'Invoice checked against PO and GRN.',
        ])->assertOk();

        $first="supplier_code,invoice_number,bank_transaction_reference,debit_amount_minor,currency_code,value_date\nINV-SUP,SUP-INV-100,BANK-001,2000,USD,".now()->toDateString()."\n";
        $this->post('/api/v1/admin/access/supplier-invoices/payments/import',[
            'bank_account_ref'=>'CHACHA-USD-01','statement'=>UploadedFile::fake()->createWithContent('partial.csv',$first),
        ],['Accept'=>'application/json'])->assertOk()->assertJsonPath('result.matched_count',1);
        $this->assertDatabaseHas('supplier_invoices',['id'=>$id,'paid_minor'=>2000,'status'=>'partially_paid']);
        $this->assertDatabaseHas('supplier_payment_import_rows',['invoice_number'=>'SUP-INV-100','bank_transaction_reference'=>'BANK-001','status'=>'matched']);

        $second="supplier_code,invoice_number,bank_transaction_reference,debit_amount_minor,currency_code,value_date\nINV-SUP,SUP-INV-100,BANK-002,4250,USD,".now()->toDateString()."\n";
        $this->post('/api/v1/admin/access/supplier-invoices/payments/import',[
            'bank_account_ref'=>'CHACHA-USD-01','statement'=>UploadedFile::fake()->createWithContent('final.csv',$second),
        ],['Accept'=>'application/json'])->assertOk()->assertJsonPath('result.matched_count',1);
        $this->assertDatabaseHas('supplier_invoices',['id'=>$id,'paid_minor'=>6250,'status'=>'paid']);
        $this->assertDatabaseHas('supplier_payment_import_rows',['invoice_number'=>'SUP-INV-100','bank_transaction_reference'=>'BANK-002','status'=>'matched']);
        $this->assertDatabaseHas('payment_ledger_journals',['source_type'=>'supplier_invoice_bank_payment','status'=>'posted']);
    }


    public function test_unmatched_bank_statement_row_is_quarantined_without_changing_invoice_balance(): void
    {
        $creator=$this->admin();$approver=$this->admin();$f=$this->receivedOrder($creator,$approver,2);
        $invoice=$this->invoice($creator,$f,2)->assertCreated()->json('invoice');
        $this->actingAs($approver,'sanctum')->postJson('/api/v1/admin/access/supplier-invoices/'.$invoice['id'].'/review',[
            'decision'=>'approved','note'=>'Invoice checked against PO and GRN.',
        ])->assertOk();
        $csv="supplier_code,invoice_number,bank_transaction_reference,debit_amount_minor,currency_code,value_date\nINV-SUP,SUP-INV-100,BANK-OVER,999999,USD,".now()->toDateString()."\n";
        $this->actingAs($approver,'sanctum')->post('/api/v1/admin/access/supplier-invoices/payments/import',[
            'bank_account_ref'=>'CHACHA-SUPPLIER-BANK','statement'=>UploadedFile::fake()->createWithContent('over.csv',$csv),
        ],['Accept'=>'application/json'],['Accept'=>'application/json'])->assertOk()->assertJsonPath('result.review_required_count',1);
        $this->assertDatabaseHas('supplier_payment_import_rows',['bank_transaction_reference'=>'BANK-OVER','status'=>'review_required']);
        $this->actingAs($approver,'sanctum')->getJson('/api/v1/admin/access/supplier-payment-import-rows?status=review_required')->assertOk()->assertJsonPath('data.0.bank_transaction_reference','BANK-OVER');
        $this->assertDatabaseHas('supplier_invoices',['id'=>$invoice['id'],'paid_minor'=>0,'status'=>'approved']);
        $this->assertDatabaseMissing('supplier_invoice_payments',['bank_transaction_reference'=>'BANK-OVER']);
    }

    public function test_invoice_creator_cannot_approve_own_invoice_and_non_admin_is_blocked(): void
    {
        $creator=$this->admin();$approver=$this->admin();$f=$this->receivedOrder($creator,$approver,2);
        $invoice=$this->invoice($creator,$f,2)->assertCreated()->json('invoice');
        $this->actingAs($creator,'sanctum')->postJson('/api/v1/admin/access/supplier-invoices/'.$invoice['id'].'/review',[
            'decision'=>'approved','note'=>'Attempted self approval.',
        ])->assertForbidden();
        $this->actingAs(User::factory()->create(),'sanctum')
            ->getJson('/api/v1/admin/access/supplier-invoices?business_id='.$f['business'])->assertForbidden();
    }
}

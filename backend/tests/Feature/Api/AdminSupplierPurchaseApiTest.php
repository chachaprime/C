<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminSupplierPurchaseApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role=Role::query()->firstOrCreate(['code'=>'super_admin'],['name'=>'Super Admin','guard_name'=>'web','is_system'=>true]);
        $user=User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    private function fixtures(): array
    {
        $now=now();
        $business=DB::table('businesses')->insertGetId([
            'name'=>'Test Seller','slug'=>'test-seller-'.uniqid(),'business_type'=>'seller','status'=>'active',
            'created_at'=>$now,'updated_at'=>$now,
        ]);
        $warehouse=DB::table('warehouses')->insertGetId([
            'business_id'=>$business,'name'=>'Main Warehouse','code'=>'MAIN','is_active'=>true,
            'created_at'=>$now,'updated_at'=>$now,
        ]);
        $product=DB::table('products')->insertGetId([
            'business_id'=>$business,'name'=>'Test Product','slug'=>'test-product-'.uniqid(),
            'sku'=>'SKU-'.strtoupper(uniqid()),'currency_code'=>'USD','price'=>20.00,'stock_quantity'=>0,
            'minimum_order_quantity'=>1,'status'=>'active','is_featured'=>false,
            'created_at'=>$now,'updated_at'=>$now,
        ]);
        $supplier=DB::table('suppliers')->insertGetId([
            'business_id'=>$business,'supplier_code'=>'SUP-001','name'=>'Verified Supplier','status'=>'active',
            'created_at'=>$now,'updated_at'=>$now,
        ]);
        return compact('business','warehouse','product','supplier');
    }

    public function test_purchase_order_receipt_updates_warehouse_and_product_stock_once(): void
    {
        $f=$this->fixtures();
        $creator=$this->admin();
        $approver=$this->admin();
        $created=$this->actingAs($creator,'sanctum')->postJson('/api/v1/admin/access/purchase-orders',[
            'business_id'=>$f['business'],'supplier_id'=>$f['supplier'],'warehouse_id'=>$f['warehouse'],
            'currency_code'=>'USD','items'=>[[
                'product_id'=>$f['product'],'ordered_quantity'=>8,'unit_cost_minor'=>1250,
            ]],
        ])->assertCreated()->assertJsonPath('purchase_order.status','draft');
        $poId=$created->json('purchase_order.id');
        $itemId=$created->json('purchase_order.items.0.id');

        $this->actingAs($approver,'sanctum')
            ->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/approve',['note'=>'Supplier and quantities verified.'])
            ->assertOk()->assertJsonPath('purchase_order.status','approved');

        $this->actingAs($approver,'sanctum')
            ->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/goods-receipts',[
                'supplier_delivery_reference'=>'DEL-001',
                'items'=>[['purchase_order_item_id'=>$itemId,'quantity_received'=>5,'batch_number'=>'LOT-DEL-001','expiry_date'=>now()->addDays(10)->toDateString()]],
            ])->assertCreated()->assertJsonPath('goods_receipt.items.0.quantity_received',5);

        $receiptNumber=DB::table('goods_receipts')->value('receipt_number');
        $this->actingAs($approver,'sanctum')
            ->getJson('/api/v1/admin/access/purchase-orders?business_id='.$f['business'])
            ->assertOk()
            ->assertJsonPath('data.0.receipts_count',1)
            ->assertJsonPath('data.0.receipts.0.items.0.quantity_received',5)
            ->assertJsonPath('data.0.receipts.0.receipt_number',$receiptNumber);

        $this->assertDatabaseHas('warehouse_stock_batches',['warehouse_id'=>$f['warehouse'],'product_id'=>$f['product'],'batch_number'=>'LOT-DEL-001','quantity_received'=>5,'quantity_remaining'=>5]);
        $this->actingAs($approver,'sanctum')->getJson('/api/v1/admin/access/stock-batches?business_id='.$f['business'].'&expiry_status=near_expiry')
            ->assertOk()->assertJsonPath('summary.near_expiry',1)->assertJsonPath('batches.data.0.batch_number','LOT-DEL-001');
        $this->assertDatabaseHas('warehouse_stocks',['warehouse_id'=>$f['warehouse'],'product_id'=>$f['product'],'quantity'=>5]);
        $this->assertDatabaseHas('products',['id'=>$f['product'],'stock_quantity'=>5]);
        $this->assertDatabaseHas('purchase_order_items',['id'=>$itemId,'received_quantity'=>5]);
        $this->assertDatabaseHas('warehouse_movements',['reference'=>$created->json('purchase_order.po_number') ? DB::table('goods_receipts')->value('receipt_number') : null,'movement_type'=>'receive','quantity_change'=>5]);
        $this->assertDatabaseHas('purchase_orders',['id'=>$poId,'status'=>'partially_received']);
    }

    public function test_supplier_must_be_active_before_purchase_order_creation(): void
    {
        $f=$this->fixtures();
        DB::table('suppliers')->where('id',$f['supplier'])->update(['status'=>'pending_review']);
        $this->actingAs($this->admin(),'sanctum')
            ->postJson('/api/v1/admin/access/purchase-orders',[
                'business_id'=>$f['business'],'supplier_id'=>$f['supplier'],'warehouse_id'=>$f['warehouse'],
                'currency_code'=>'USD','items'=>[['product_id'=>$f['product'],'ordered_quantity'=>1,'unit_cost_minor'=>100]],
            ])->assertUnprocessable();
    }

    public function test_supplier_procurement_analytics_keeps_invoice_totals_separated_by_currency(): void
    {
        $f = $this->fixtures();
        $now = now();
        DB::table('supplier_invoices')->insert([
            'business_id' => $f['business'], 'supplier_id' => $f['supplier'],
            'purchase_order_id' => DB::table('purchase_orders')->insertGetId([
                'business_id' => $f['business'], 'supplier_id' => $f['supplier'],
                'warehouse_id' => $f['warehouse'], 'po_number' => 'CH-PO-ANALYTICS-001',
                'currency_code' => 'USD', 'status' => 'received',
                'created_at' => $now, 'updated_at' => $now,
            ]),
            'invoice_number' => 'INV-ANALYTICS-001', 'currency_code' => 'USD',
            'total_minor' => 12500, 'paid_minor' => 2500, 'invoice_date' => today()->toDateString(),
            'due_date' => today()->subDay()->toDateString(), 'status' => 'partially_paid',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/supplier-procurement-analytics?business_id='.$f['business'])
            ->assertOk()
            ->assertJsonPath('summary.supplier_count', 1)
            ->assertJsonPath('summary.active_suppliers', 1)
            ->assertJsonPath('summary.purchase_order_count', 1)
            ->assertJsonPath('invoice_totals_by_currency.0.currency_code', 'USD')
            ->assertJsonPath('invoice_totals_by_currency.0.invoiced_minor', 12500)
            ->assertJsonPath('invoice_totals_by_currency.0.paid_minor', 2500)
            ->assertJsonPath('invoice_totals_by_currency.0.outstanding_minor', 10000)
            ->assertJsonPath('overdue_by_currency.0.overdue_minor', 10000);
    }

    public function test_non_admin_cannot_access_supplier_management(): void
    {
        $this->actingAs(User::factory()->create(),'sanctum')
            ->getJson('/api/v1/admin/access/suppliers?business_id=1')
            ->assertForbidden();
    }
    public function test_supplier_purchase_return_requires_separate_approval_and_posts_credit_note(): void
    {
        $f = $this->fixtures();
        $creator = $this->admin();
        $approver = $this->admin();
        $created = $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders', [
            'business_id' => $f['business'], 'supplier_id' => $f['supplier'], 'warehouse_id' => $f['warehouse'],
            'currency_code' => 'USD', 'items' => [['product_id' => $f['product'], 'ordered_quantity' => 8, 'unit_cost_minor' => 1250]],
        ])->assertCreated();
        $poId = $created->json('purchase_order.id');
        $itemId = $created->json('purchase_order.items.0.id');
        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/approve', [
            'note' => 'Approved supplier order and terms.',
        ])->assertOk();
        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/goods-receipts', [
            'items' => [['purchase_order_item_id' => $itemId, 'quantity_received' => 5, 'batch_number' => 'RET-LOT-001']],
        ])->assertCreated();

        $return = $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/supplier-purchase-returns', [
            'business_id' => $f['business'], 'purchase_order_id' => $poId,
            'reason' => 'Three units were damaged in transit and must be returned.',
            'supplier_credit_note_number' => 'CN-SUP-001',
            'items' => [['purchase_order_item_id' => $itemId, 'quantity_returned' => 3, 'batch_number' => 'RET-LOT-001']],
        ])->assertCreated()->assertJsonPath('supplier_return.status', 'pending_review');
        $this->assertSame(5, (int) DB::table('products')->where('id', $f['product'])->value('stock_quantity'));

        $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/supplier-purchase-returns/'.$return->json('supplier_return.id').'/review', [
            'decision' => 'approved', 'note' => 'Verified damaged units and supplier credit note.',
        ])->assertForbidden();

        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/supplier-purchase-returns/'.$return->json('supplier_return.id').'/review', [
            'decision' => 'approved', 'note' => 'Verified damaged units and supplier credit note.',
        ])->assertOk()->assertJsonPath('supplier_return.status', 'approved');

        $this->assertSame(2, (int) DB::table('products')->where('id', $f['product'])->value('stock_quantity'));
        $this->assertDatabaseHas('warehouse_stocks', ['warehouse_id' => $f['warehouse'], 'product_id' => $f['product'], 'quantity' => 2]);
        $this->assertDatabaseHas('warehouse_stock_batches', ['batch_number' => 'RET-LOT-001', 'quantity_remaining' => 2]);
        $this->assertDatabaseHas('payment_ledger_journals', ['source_type' => 'supplier_purchase_return', 'source_id' => $return->json('supplier_return.id')]);
        $journalId = DB::table('payment_ledger_journals')->where('source_type', 'supplier_purchase_return')->where('source_id', $return->json('supplier_return.id'))->value('id');
        $this->assertDatabaseHas('payment_ledger_postings', ['journal_id' => $journalId, 'account_code' => 'supplier_accounts_payable', 'direction' => 'debit', 'amount_minor' => 3750, 'currency_code' => 'USD']);
        $this->assertDatabaseHas('payment_ledger_postings', ['journal_id' => $journalId, 'account_code' => 'inventory_asset', 'direction' => 'credit', 'amount_minor' => 3750, 'currency_code' => 'USD']);
    }

    public function test_supplier_quality_claim_requires_independent_review_and_resolution_evidence(): void
    {
        $f = $this->fixtures();
        $creator = $this->admin();
        $approver = $this->admin();
        $created = $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders', [
            'business_id' => $f['business'], 'supplier_id' => $f['supplier'], 'warehouse_id' => $f['warehouse'],
            'currency_code' => 'USD', 'items' => [['product_id' => $f['product'], 'ordered_quantity' => 6, 'unit_cost_minor' => 2500]],
        ])->assertCreated();
        $poId = $created->json('purchase_order.id');
        $itemId = $created->json('purchase_order.items.0.id');
        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/approve', [
            'note' => 'Supplier order reviewed and approved.',
        ])->assertOk();
        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/goods-receipts', [
            'items' => [['purchase_order_item_id' => $itemId, 'quantity_received' => 4, 'batch_number' => 'QUALITY-LOT-01']],
        ])->assertCreated();

        $claim = $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/supplier-quality-claims', [
            'business_id' => $f['business'], 'purchase_order_id' => $poId, 'purchase_order_item_id' => $itemId,
            'claim_type' => 'defective', 'severity' => 'high', 'quantity_affected' => 2,
            'batch_number' => 'QUALITY-LOT-01', 'description' => 'Two units failed the documented quality inspection.',
            'evidence_reference' => 'QC-REPORT-2026-001', 'requested_resolution' => 'replacement',
        ])->assertCreated()->assertJsonPath('claim.status', 'pending_review');

        $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/supplier-quality-claims/'.$claim->json('claim.id').'/review', [
            'decision' => 'approved', 'approved_resolution' => 'replacement', 'note' => 'Verified quality report.',
        ])->assertForbidden();

        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/supplier-quality-claims/'.$claim->json('claim.id').'/review', [
            'decision' => 'approved', 'approved_resolution' => 'replacement', 'note' => 'Verified quality report and batch details.',
        ])->assertOk()->assertJsonPath('claim.status', 'approved');

        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/supplier-quality-claims/'.$claim->json('claim.id').'/resolve', [
            'resolution_note' => 'Replacement shipment confirmed by supplier.',
        ])->assertUnprocessable();

        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/supplier-quality-claims/'.$claim->json('claim.id').'/resolve', [
            'supplier_case_reference' => 'SUP-REPL-2026-44',
            'resolution_note' => 'Supplier replacement shipment accepted for tracking.',
        ])->assertOk()->assertJsonPath('claim.status', 'resolved');

        $this->assertSame(4, (int) DB::table('products')->where('id', $f['product'])->value('stock_quantity'));
        $this->assertDatabaseHas('supplier_quality_claims', [
            'id' => $claim->json('claim.id'), 'status' => 'resolved',
            'supplier_case_reference' => 'SUP-REPL-2026-44', 'batch_number' => 'QUALITY-LOT-01',
        ]);
    }

    public function test_supplier_performance_scorecard_reports_delivery_quality_and_returns(): void
    {
        $f = $this->fixtures();
        $creator = $this->admin();
        $approver = $this->admin();
        $created = $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders', [
            'business_id' => $f['business'], 'supplier_id' => $f['supplier'], 'warehouse_id' => $f['warehouse'],
            'currency_code' => 'USD', 'expected_at' => now()->subDay()->toDateString(),
            'items' => [['product_id' => $f['product'], 'ordered_quantity' => 5, 'unit_cost_minor' => 1000]],
        ])->assertCreated();
        $poId = $created->json('purchase_order.id');
        $itemId = $created->json('purchase_order.items.0.id');
        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/approve', [
            'note' => 'Approved for supplier scorecard test.',
        ])->assertOk();
        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/purchase-orders/'.$poId.'/goods-receipts', [
            'items' => [['purchase_order_item_id' => $itemId, 'quantity_received' => 5, 'batch_number' => 'SCORE-LOT-01']],
        ])->assertCreated();

        $this->actingAs($approver, 'sanctum')->getJson('/api/v1/admin/access/supplier-performance-scorecard?business_id='.$f['business'])
            ->assertOk()
            ->assertJsonPath('scorecards.0.supplier_id', $f['supplier'])
            ->assertJsonPath('scorecards.0.purchase_order_count', 1)
            ->assertJsonPath('scorecards.0.received_order_count', 1)
            ->assertJsonPath('scorecards.0.on_time_delivery_rate', 0)
            ->assertJsonPath('scorecards.0.quality_acceptance_rate', 100)
            ->assertJsonPath('scorecards.0.return_rate', 0)
            ->assertJsonPath('scorecards.0.performance_score', 66.7);
    }

    public function test_supplier_contract_requires_separate_approval_and_tracks_expiry_terms(): void
    {
        $f = $this->fixtures();
        $creator = $this->admin();
        $approver = $this->admin();
        $created = $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/supplier-contracts', [
            'business_id' => $f['business'], 'supplier_id' => $f['supplier'],
            'title' => 'Annual supply and delivery agreement', 'currency_code' => 'USD',
            'payment_terms' => 'Net 30 days after approved invoice',
            'delivery_commitments' => 'Deliver accepted purchase order quantities within 10 business days.',
            'effective_from' => now()->toDateString(), 'effective_until' => now()->addYear()->toDateString(),
            'notice_days' => 45, 'document_reference' => 'DOC-STORE/CONTRACT-001',
        ])->assertCreated()->assertJsonPath('contract.status', 'draft');
        $contractId = $created->json('contract.id');

        $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/supplier-contracts/'.$contractId.'/submit')
            ->assertOk()->assertJsonPath('contract.status', 'pending_approval');

        $this->actingAs($creator, 'sanctum')->postJson('/api/v1/admin/access/supplier-contracts/'.$contractId.'/review', [
            'decision' => 'approved', 'note' => 'Contract reviewed and accepted.',
        ])->assertForbidden();

        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/supplier-contracts/'.$contractId.'/review', [
            'decision' => 'approved', 'note' => 'Terms and supplier agreement verified.',
        ])->assertOk()->assertJsonPath('contract.status', 'active');

        $this->actingAs($approver, 'sanctum')->getJson('/api/v1/admin/access/supplier-contracts?business_id='.$f['business'])
            ->assertOk()->assertJsonPath('data.0.contract_number', $created->json('contract.contract_number'))
            ->assertJsonPath('data.0.lifecycle_status', 'active')
            ->assertJsonPath('data.0.payment_terms', 'Net 30 days after approved invoice')
            ->assertJsonPath('data.0.notice_days', 45);

        $this->actingAs($approver, 'sanctum')->postJson('/api/v1/admin/access/supplier-contracts/'.$contractId.'/terminate', [
            'reason' => 'Supplier agreement ended by mutual written notice.',
        ])->assertOk()->assertJsonPath('contract.status', 'terminated');
    }

    public function test_supplier_compliance_document_is_private_and_requires_independent_review(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $f = $this->fixtures();
        $uploader = $this->admin();
        $reviewer = $this->admin();

        $upload = $this->actingAs($uploader, 'sanctum')->post('/api/v1/admin/access/supplier-compliance-documents', [
            'business_id' => $f['business'],
            'supplier_id' => $f['supplier'],
            'document_type' => 'business_license',
            'title' => 'Supplier business license',
            'issuing_country' => 'cn',
            'issuing_authority' => 'Market Supervision Administration',
            'issued_at' => now()->subYear()->toDateString(),
            'expires_at' => now()->addDays(14)->toDateString(),
            'submitter_note' => 'Current license supplied for verification.',
            'file' => \Illuminate\Http\UploadedFile::fake()->create('business-license.pdf', 32, 'application/pdf'),
        ])->assertCreated()->assertJsonPath('status', 'pending_review');

        $documentId = $upload->json('document_id');
        $document = DB::table('supplier_compliance_documents')->where('id', $documentId)->first();
        $this->assertNotNull($document);
        $this->assertSame('CN', $document->issuing_country);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($document->file_path);

        $this->actingAs($uploader, 'sanctum')
            ->postJson('/api/v1/admin/access/supplier-compliance-documents/'.$documentId.'/review', [
                'decision' => 'approved', 'note' => 'Uploader must not self approve.',
            ])->assertForbidden();

        $this->actingAs($reviewer, 'sanctum')
            ->postJson('/api/v1/admin/access/supplier-compliance-documents/'.$documentId.'/review', [
                'decision' => 'approved', 'note' => 'Issuer and document validity verified.',
            ])->assertOk()->assertJsonPath('document.status', 'approved');

        $renewal = $this->actingAs($uploader, 'sanctum')->post('/api/v1/admin/access/supplier-compliance-documents', [
            'business_id' => $f['business'],
            'supplier_id' => $f['supplier'],
            'document_type' => 'business_license',
            'supersedes_document_id' => $documentId,
            'title' => 'Renewed supplier business license',
            'issuing_country' => 'CN',
            'issued_at' => now()->toDateString(),
            'expires_at' => now()->addYear()->toDateString(),
            'file' => \Illuminate\Http\UploadedFile::fake()->create('business-license-renewed.pdf', 32, 'application/pdf'),
        ])->assertCreated()->assertJsonPath('status', 'pending_review');
        $this->assertDatabaseHas('supplier_compliance_documents', [
            'id' => $renewal->json('document_id'),
            'supersedes_document_id' => $documentId,
            'status' => 'pending_review',
        ]);

        $this->actingAs($reviewer, 'sanctum')
            ->getJson('/api/v1/admin/access/supplier-compliance-documents?business_id='.$f['business'].'&expiry=expiring_soon')
            ->assertOk()
            ->assertJsonPath('documents.data.0.id', $documentId)
            ->assertJsonPath('documents.data.0.status', 'approved')
            ->assertJsonPath('summary.expiring_soon', 1)
            ->assertJsonPath('summary.pending_review', 1);

        $this->actingAs($reviewer, 'sanctum')
            ->getJson('/api/v1/admin/access/supplier-compliance-risk?business_id='.$f['business'])
            ->assertOk()
            ->assertJsonPath('summary.expiring_soon_documents', 1)
            ->assertJsonPath('summary.pending_reviews', 1)
            ->assertJsonPath('suppliers.0.risk_level', 'medium')
            ->assertJsonPath('reminders.0.document_number', $document->document_number);

        $this->actingAs($reviewer, 'sanctum')
            ->get('/api/v1/admin/access/supplier-compliance-documents/'.$documentId.'/download')
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=business-license.pdf');
    }

    public function test_supplier_compliance_upload_rejects_supplier_from_another_business(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $f = $this->fixtures();
        $otherBusiness = DB::table('businesses')->insertGetId([
            'name' => 'Other Business', 'slug' => 'other-business-'.uniqid(), 'business_type' => 'seller',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->admin(), 'sanctum')->post('/api/v1/admin/access/supplier-compliance-documents', [
            'business_id' => $otherBusiness,
            'supplier_id' => $f['supplier'],
            'document_type' => 'tax_certificate',
            'title' => 'Cross-business document attempt',
            'file' => \Illuminate\Http\UploadedFile::fake()->create('tax.pdf', 12, 'application/pdf'),
        ])->assertNotFound();

        $this->assertDatabaseCount('supplier_compliance_documents', 0);
    }

}

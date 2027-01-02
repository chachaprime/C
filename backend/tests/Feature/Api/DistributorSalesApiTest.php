<?php

namespace Tests\Feature\Api;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DistributorSalesApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $now = now();
        $role = Role::query()->create(['name' => 'Distributor Sales', 'code' => 'distributor-sales']);
        $permissions = collect([
            ['name' => 'View orders', 'code' => 'orders.view'],
            ['name' => 'Manage orders', 'code' => 'orders.manage'],
            ['name' => 'Manage retailers', 'code' => 'retailers.manage'],
            ['name' => 'View expenses', 'code' => 'expenses.view'],
            ['name' => 'Manage expenses', 'code' => 'expenses.manage'],
            ['name' => 'View inventory', 'code' => 'inventory.view'],
        ])->map(fn (array $permission) => Permission::query()->create([...$permission, 'module' => 'orders']));
        $role->permissions()->attach($permissions->pluck('id'));

        $business = DB::table('businesses')->insertGetId([
            'name' => 'Wholesale Distributor', 'slug' => 'wholesale-distributor-'.uniqid(),
            'business_type' => 'distributor', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $creator = User::factory()->create();
        $approver = User::factory()->create();
        foreach ([$creator, $approver] as $user) {
            DB::table('business_members')->insert([
                'business_id' => $business, 'user_id' => $user->id, 'role_id' => $role->id,
                'status' => 'active', 'joined_at' => $now,
            ]);
        }

        $retailerBusiness = DB::table('businesses')->insertGetId([
            'name' => 'Wholesale Retailer', 'slug' => 'wholesale-retailer-'.uniqid(),
            'business_type' => 'seller', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $retailerRole = Role::query()->create(['name' => 'Retailer Buyer', 'code' => 'retailer-buyer']);
        $retailerPermissions = collect([
            ['name' => 'View retailer orders', 'code' => 'orders.view'],
            ['name' => 'Manage retailer orders', 'code' => 'orders.manage'],
        ])->map(fn (array $permission) => Permission::query()->firstOrCreate(
            ['code' => $permission['code']],
            ['name' => $permission['name'], 'module' => 'orders'],
        ));
        $retailerRole->permissions()->attach($retailerPermissions->pluck('id'));
        $retailerUser = User::factory()->create();
        DB::table('business_members')->insert([
            'business_id' => $retailerBusiness, 'user_id' => $retailerUser->id, 'role_id' => $retailerRole->id,
            'status' => 'active', 'joined_at' => $now,
        ]);
        $country = DB::table('countries')->insertGetId([
            'code' => 'CN', 'name' => 'China', 'currency_code' => 'CNY', 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $city = DB::table('cities')->insertGetId([
            'country_id' => $country, 'name' => 'Yiwu', 'slug' => 'yiwu',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $territory = DB::table('distributor_territories')->insertGetId([
            'business_id' => $business, 'country_id' => $country, 'city_id' => $city,
            'territory_name' => 'Yiwu Central', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $retailer = DB::table('distributor_retailers')->insertGetId([
            'distributor_business_id' => $business, 'retailer_business_id' => $retailerBusiness,
            'territory_id' => $territory, 'status' => 'active',
            'credit_limit_minor' => 50000, 'credit_used_minor' => 0, 'credit_reserved_minor' => 0,
            'credit_currency' => 'CNY', 'payment_terms' => 'net_30',
            'created_by' => $creator->id, 'reviewed_by' => $approver->id, 'reviewed_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $warehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $business, 'name' => 'Wholesale Warehouse', 'code' => 'WHOLESALE',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $product = DB::table('products')->insertGetId([
            'business_id' => $business, 'name' => 'Wholesale Rice Bag',
            'slug' => 'wholesale-rice-'.uniqid(), 'sku' => 'RICE-001',
            'currency_code' => 'CNY', 'price' => 100, 'stock_quantity' => 25,
            'minimum_order_quantity' => 1, 'status' => 'active', 'is_featured' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('warehouse_stocks')->insert([
            'warehouse_id' => $warehouse, 'product_id' => $product, 'quantity' => 25,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return compact('creator', 'approver', 'retailerUser', 'retailerBusiness', 'business', 'retailer', 'warehouse', 'product', 'role');
    }

    private function createOrder(array $f, string $paymentType = 'credit', int $quantity = 3): int
    {
        $response = $this->actingAs($f['creator'], 'sanctum')->postJson('/api/v1/businesses/'.$f['business'].'/distributor-sales/orders', [
            'retailer_link_id' => $f['retailer'], 'warehouse_id' => $f['warehouse'],
            'payment_type' => $paymentType, 'currency_code' => 'CNY',
            'items' => [['product_id' => $f['product'], 'quantity' => $quantity, 'unit_price_minor' => 10000]],
        ])->assertCreated()->assertJsonPath('order.status', 'draft');

        return (int) $response->json('order.id');
    }



    public function test_distributor_supplier_payables_reports_approved_balance_aging_and_bank_matched_payments(): void
    {
        $f = $this->fixture();
        $now = now();
        $supplier = DB::table('suppliers')->insertGetId([
            'business_id' => $f['business'], 'supplier_code' => 'DIST-AP-001',
            'name' => 'Distributor Approved Supplier', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $po = DB::table('purchase_orders')->insertGetId([
            'business_id' => $f['business'], 'supplier_id' => $supplier,
            'warehouse_id' => $f['warehouse'], 'po_number' => 'CH-PO-AP-001',
            'currency_code' => 'CNY', 'status' => 'received',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $invoice = DB::table('supplier_invoices')->insertGetId([
            'business_id' => $f['business'], 'supplier_id' => $supplier,
            'purchase_order_id' => $po, 'invoice_number' => 'DIST-AP-INV-001',
            'currency_code' => 'CNY', 'total_minor' => 30000, 'paid_minor' => 10000,
            'invoice_date' => today()->subDays(60)->toDateString(),
            'due_date' => today()->subDays(45)->toDateString(), 'status' => 'partially_paid',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('supplier_invoice_payments')->insert([
            'supplier_invoice_id' => $invoice, 'bank_account_ref' => 'DIST-BANK-01',
            'bank_transaction_reference' => 'DIST-BANK-TX-001', 'currency_code' => 'CNY',
            'amount_minor' => 10000, 'value_date' => today()->subDays(10)->toDateString(),
            'statement_file_sha256' => hash('sha256', 'dist-supplier-payment-statement'),
            'recorded_by' => $f['approver']->id, 'recorded_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $paymentId = (int) DB::table('supplier_invoice_payments')->where('bank_transaction_reference', 'DIST-BANK-TX-001')->value('id');
        $journalId = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-SUPPAY-'.$paymentId, 'source_type' => 'supplier_invoice_bank_payment',
            'source_id' => $paymentId, 'currency_code' => 'CNY',
            'effective_at' => today()->subDays(10)->toDateString(), 'recorded_at' => $now,
            'status' => 'posted', 'metadata' => json_encode(['supplier_invoice_id' => $invoice]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert([
            ['journal_id' => $journalId, 'account_code' => 'supplier_accounts_payable', 'direction' => 'debit', 'amount_minor' => 10000, 'currency_code' => 'CNY', 'created_at' => $now],
            ['journal_id' => $journalId, 'account_code' => 'bank_cash', 'direction' => 'credit', 'amount_minor' => 10000, 'currency_code' => 'CNY', 'created_at' => $now],
        ]);

        $this->actingAs($f['approver'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/distributor-finance/supplier-payables')
            ->assertOk()
            ->assertJsonPath('payables_by_currency.0.currency_code', 'CNY')
            ->assertJsonPath('payables_by_currency.0.outstanding_minor', 20000)
            ->assertJsonPath('payables_by_currency.0.bank_matched_paid_minor', 10000)
            ->assertJsonPath('payables_by_currency.0.overdue_minor', 20000)
            ->assertJsonPath('aging_by_currency.0.days_31_60_minor', 20000)
            ->assertJsonPath('bank_matched_payments_by_currency.0.bank_matched_supplier_payments_minor', 10000)
            ->assertJsonPath('invoices.data.0.invoice_number', 'DIST-AP-INV-001');
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/distributor-finance/bank-cash-outflows?from='.today()->subDays(20)->toDateString().'&to='.today()->toDateString())
            ->assertOk()
            ->assertJsonPath('periods.0.currency_code', 'CNY')
            ->assertJsonPath('periods.0.supplier_payment_outflow_minor', 10000)
            ->assertJsonPath('periods.0.total_verified_outflow_minor', 10000)
            ->assertJsonPath('totals_by_currency.0.total_verified_outflow_minor', 10000);
    }

    public function test_distributor_dispatch_consumes_fifo_cost_layer_and_posts_cogs(): void
    {
        $f = $this->fixture();
        $now = now();
        $supplier = DB::table('suppliers')->insertGetId([
            'business_id' => $f['business'], 'supplier_code' => 'DIST-SUP-001',
            'name' => 'Approved Cost Supplier', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $purchaseOrder = DB::table('purchase_orders')->insertGetId([
            'business_id' => $f['business'], 'supplier_id' => $supplier,
            'warehouse_id' => $f['warehouse'], 'po_number' => 'CH-PO-DIST-COST-001',
            'currency_code' => 'CNY', 'status' => 'received',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $poItem = DB::table('purchase_order_items')->insertGetId([
            'purchase_order_id' => $purchaseOrder, 'product_id' => $f['product'],
            'ordered_quantity' => 20, 'received_quantity' => 20, 'unit_cost_minor' => 2500,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $invoice = DB::table('supplier_invoices')->insertGetId([
            'business_id' => $f['business'], 'supplier_id' => $supplier,
            'purchase_order_id' => $purchaseOrder, 'invoice_number' => 'DIST-COST-INV-001',
            'currency_code' => 'CNY', 'total_minor' => 50000, 'paid_minor' => 0,
            'invoice_date' => today()->toDateString(), 'status' => 'approved',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $invoiceItem = DB::table('supplier_invoice_items')->insertGetId([
            'supplier_invoice_id' => $invoice, 'purchase_order_item_id' => $poItem,
            'quantity_invoiced' => 20, 'unit_cost_minor' => 2500, 'line_total_minor' => 50000,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('inventory_cost_layers')->insert([
            'business_id' => $f['business'], 'warehouse_id' => $f['warehouse'],
            'product_id' => $f['product'], 'supplier_invoice_id' => $invoice,
            'supplier_invoice_item_id' => $invoiceItem, 'currency_code' => 'CNY',
            'quantity_received' => 20, 'quantity_remaining' => 20,
            'unit_cost_minor' => 2500, 'remaining_value_minor' => 50000,
            'received_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $orderId = $this->createOrder($f, 'credit', 3);
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/approve', [])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/dispatch', [])
            ->assertOk()->assertJsonPath('costing_status', 'fifo_cost_posted');

        $this->assertDatabaseHas('inventory_cost_layers', [
            'supplier_invoice_item_id' => $invoiceItem,
            'quantity_remaining' => 17,
            'remaining_value_minor' => 42500,
        ]);
        $movementId = DB::table('warehouse_movements')->where('reference', DB::table('distributor_sales_orders')->where('id', $orderId)->value('order_number'))->value('id');
        $this->assertDatabaseHas('payment_ledger_journals', [
            'source_type' => 'warehouse_dispatch_cogs',
            'source_id' => $movementId,
            'currency_code' => 'CNY',
            'status' => 'posted',
        ]);
        $this->assertDatabaseHas('payment_ledger_postings', [
            'account_code' => 'cost_of_goods_sold',
            'direction' => 'debit',
            'amount_minor' => 7500,
            'currency_code' => 'CNY',
        ]);
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/distributor-finance/profit-loss')
            ->assertOk()
            ->assertJsonPath('statements.0.cost_of_goods_sold_minor', 7500)
            ->assertJsonPath('statements.0.gross_margin_minor', 22500);
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/distributor-finance/monthly-statements?from='.today()->startOfMonth()->toDateString().'&to='.today()->toDateString())
            ->assertOk()
            ->assertJsonPath('statements.0.currency_code', 'CNY')
            ->assertJsonPath('statements.0.gross_sales_minor', 30000)
            ->assertJsonPath('statements.0.cost_of_goods_sold_minor', 7500)
            ->assertJsonPath('statements.0.management_contribution_minor', 22500);
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['business'].'/distributor-finance/inventory-valuation')
            ->assertOk()
            ->assertJsonPath('inventory.data.0.quantity_remaining', 17)
            ->assertJsonPath('inventory.data.0.costed_value_minor', 42500)
            ->assertJsonPath('inventory.data.0.quantity_variance', -5);
    }

    public function test_credit_order_is_reserved_approved_and_dispatched_with_atomic_stock_and_credit_ledger_updates(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $orderId = $this->createOrder($f);

        $this->assertDatabaseHas('distributor_retailers', ['id' => $f['retailer'], 'credit_reserved_minor' => 30000, 'credit_used_minor' => 0]);
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/approve', [])->assertOk()->assertJsonPath('order.status', 'approved');
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/dispatch', [])->assertOk()->assertJsonPath('order.status', 'dispatched')->assertJsonPath('costing_status', 'missing_or_insufficient_cost_layers');

        $this->assertDatabaseHas('warehouse_stocks', ['warehouse_id' => $f['warehouse'], 'product_id' => $f['product'], 'quantity' => 22]);
        $this->assertDatabaseHas('products', ['id' => $f['product'], 'stock_quantity' => 22]);
        $this->assertDatabaseHas('warehouse_movements', ['reference' => DB::table('distributor_sales_orders')->where('id', $orderId)->value('order_number'), 'movement_type' => 'dispatch', 'quantity_change' => -3]);
        $this->assertDatabaseHas('distributor_retailers', ['id' => $f['retailer'], 'credit_reserved_minor' => 0, 'credit_used_minor' => 30000]);
        $this->assertDatabaseHas('distributor_retailer_credit_ledger', ['retailer_link_id' => $f['retailer'], 'sales_order_id' => $orderId, 'entry_type' => 'order_debit', 'amount_minor' => 30000]);
        DB::table('distributor_sales_orders')->where('id', $orderId)->update(['dispatched_at' => now()->subDays(40)]);
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson($base.'/credit-risk?currency_code=CNY')
            ->assertOk()
            ->assertJsonPath('retailers.0.risk_level', 'high')
            ->assertJsonPath('retailers.0.overdue_minor', 30000)
            ->assertJsonPath('retailers.0.utilization_percent', 60)
            ->assertJsonPath('summary.high_risk_count', 1);
    }

    public function test_retailer_payment_is_allocated_to_oldest_credit_order_and_reduces_exposure(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $orderId = $this->createOrder($f, 'credit', 3);
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/approve', [])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/dispatch', [])->assertOk();
        DB::table('distributor_sales_orders')->where('id', $orderId)->update(['dispatched_at' => now()->subDays(40)]);

        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/retailers/'.$f['retailer'].'/payments', [
                'amount_minor' => 10000,
                'currency_code' => 'CNY',
                'payment_channel' => 'bank_transfer',
                'payment_reference' => 'RETAILER-RECEIPT-1001',
                'received_at' => now()->toDateTimeString(),
            ])
            ->assertCreated()
            ->assertJsonPath('credit_balance_before_minor', 30000)
            ->assertJsonPath('credit_balance_after_minor', 20000)
            ->assertJsonPath('allocations.0.sales_order_id', $orderId)
            ->assertJsonPath('allocations.0.amount_minor', 10000);

        $this->assertDatabaseHas('distributor_retailers', [
            'id' => $f['retailer'], 'credit_used_minor' => 20000,
        ]);
        $this->assertDatabaseHas('distributor_retailer_payment_allocations', [
            'sales_order_id' => $orderId, 'amount_minor' => 10000,
        ]);
        $this->assertDatabaseHas('distributor_retailer_credit_ledger', [
            'retailer_link_id' => $f['retailer'], 'entry_type' => 'payment_credit',
            'amount_minor' => 10000, 'balance_before_minor' => 30000, 'balance_after_minor' => 20000,
        ]);
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson($base.'/orders')
            ->assertOk()
            ->assertJsonPath('orders.data.0.paid_minor', 10000)
            ->assertJsonPath('orders.data.0.outstanding_minor', 20000);
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson($base.'/credit-risk?currency_code=CNY')
            ->assertOk()
            ->assertJsonPath('retailers.0.overdue_minor', 20000);

        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/retailers/'.$f['retailer'].'/payments', [
                'amount_minor' => 10000, 'currency_code' => 'CNY',
                'payment_channel' => 'bank_transfer', 'payment_reference' => 'RETAILER-RECEIPT-1001',
            ])->assertUnprocessable();

        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/retailers/'.$f['retailer'].'/payments', [
                'amount_minor' => 25000, 'currency_code' => 'CNY',
                'payment_channel' => 'cash', 'payment_reference' => 'RETAILER-RECEIPT-1002',
            ])->assertUnprocessable();

        $this->actingAs($f['approver'], 'sanctum')
            ->getJson($base.'/payment-receipts?retailer_link_id='.$f['retailer'])
            ->assertOk()
            ->assertJsonPath('receipts.0.payment_reference', 'RETAILER-RECEIPT-1001')
            ->assertJsonPath('allocations.0.amount_minor', 10000);

        $receiptId = (int) DB::table('distributor_retailer_payment_receipts')->value('id');
        $batchId = DB::table('bank_statement_batches')->insertGetId([
            'bank_name' => 'Test Bank', 'bank_account_ref' => 'TEST-ACCOUNT-01',
            'currency_code' => 'CNY', 'original_filename' => 'retailer-payments.csv',
            'file_sha256' => hash('sha256', 'retailer-bank-statement'),
            'uploaded_by' => $f['approver']->id, 'row_count' => 1,
            'matched_count' => 0, 'review_count' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $bankRowId = DB::table('bank_statement_rows')->insertGetId([
            'batch_id' => $batchId, 'provider_settlement_batch_id' => null,
            'bank_transaction_reference' => 'BANK-TXN-RETAILER-1001',
            'settlement_reference' => 'RETAILER-RECEIPT-1001',
            'credit_amount_minor' => 10000, 'currency_code' => 'CNY',
            'value_date' => now(), 'reconciliation_status' => 'review_required',
            'issues' => json_encode(['provider_settlement_not_found']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $mismatchBankRowId = DB::table('bank_statement_rows')->insertGetId([
            'batch_id' => $batchId, 'provider_settlement_batch_id' => null,
            'bank_transaction_reference' => 'BANK-TXN-RETAILER-MISMATCH',
            'settlement_reference' => 'RETAILER-RECEIPT-1001',
            'credit_amount_minor' => 9999, 'currency_code' => 'CNY',
            'value_date' => now(), 'reconciliation_status' => 'review_required',
            'issues' => json_encode(['provider_settlement_not_found']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/payment-receipts/'.$receiptId.'/reconcile', [
                'bank_statement_row_id' => $mismatchBankRowId,
            ])->assertUnprocessable();


        $this->actingAs($f['approver'], 'sanctum')
            ->getJson($base.'/payment-reconciliation')
            ->assertOk()
            ->assertJsonPath('receipts.0.id', $receiptId)
            ->assertJsonPath('candidate_bank_rows.0.id', $bankRowId);

        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/payment-receipts/'.$receiptId.'/reconcile', [
                'bank_statement_row_id' => $bankRowId,
            ])
            ->assertCreated()
            ->assertJsonPath('data.receipt_id', $receiptId)
            ->assertJsonPath('data.bank_statement_row_id', $bankRowId)
            ->assertJsonPath('data.reference_match_field', 'settlement_reference');

        $this->assertDatabaseHas('distributor_retailer_bank_reconciliations', [
            'receipt_id' => $receiptId, 'bank_statement_row_id' => $bankRowId,
            'matched_amount_minor' => 10000, 'currency_code' => 'CNY',
        ]);
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson($base.'/payment-receipts?retailer_link_id='.$f['retailer'])
            ->assertOk()
            ->assertJsonPath('receipts.0.bank_transaction_reference', 'BANK-TXN-RETAILER-1001')
            ->assertJsonPath('receipts.0.bank_name', 'Test Bank');
        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/payment-receipts/'.$receiptId.'/reconcile', [
                'bank_statement_row_id' => $bankRowId,
            ])->assertConflict();

    }


    public function test_retailer_recovery_followups_track_promises_and_close_without_changing_credit(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/retailers/'.$f['retailer'].'/recovery-activities', [
                'activity_type' => 'promise_to_pay',
                'subject' => 'Retailer promised partial settlement',
                'details' => 'Buyer confirmed a bank transfer after receiving the statement.',
                'promised_amount_minor' => 12000,
                'promised_payment_date' => now()->addDays(3)->toDateString(),
                'next_action_at' => now()->addDays(3)->toDateTimeString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.currency_code', 'CNY')
            ->assertJsonPath('data.promised_amount_minor', 12000);

        $activityId = (int) DB::table('distributor_retailer_recovery_activities')->value('id');
        $this->actingAs($f['approver'], 'sanctum')
            ->getJson($base.'/recovery-activities?status=open')
            ->assertOk()
            ->assertJsonPath('summary.open_count', 1)
            ->assertJsonPath('activities.data.0.id', $activityId);

        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/recovery-activities/'.$activityId.'/close', [
                'status' => 'completed',
                'outcome' => 'promised_to_pay',
                'resolution_notes' => 'Promise recorded; waiting for actual receipt.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertDatabaseHas('distributor_retailer_recovery_activities', [
            'id' => $activityId, 'status' => 'completed',
            'outcome' => 'promised_to_pay',
        ]);
        $this->assertDatabaseHas('distributor_retailers', [
            'id' => $f['retailer'], 'credit_used_minor' => 0,
        ]);

        $this->actingAs($f['approver'], 'sanctum')
            ->postJson($base.'/recovery-activities/'.$activityId.'/close', [
                'status' => 'completed', 'outcome' => 'promised_to_pay',
            ])->assertConflict();
    }

    public function test_credit_limit_is_enforced_and_cancelling_draft_releases_reservation(): void
    {
        $f = $this->fixture();
        $this->createOrder($f, 'credit', 3);

        $this->actingAs($f['creator'], 'sanctum')->postJson('/api/v1/businesses/'.$f['business'].'/distributor-sales/orders', [
            'retailer_link_id' => $f['retailer'], 'warehouse_id' => $f['warehouse'],
            'payment_type' => 'credit', 'currency_code' => 'CNY',
            'items' => [['product_id' => $f['product'], 'quantity' => 3, 'unit_price_minor' => 10000]],
        ])->assertUnprocessable();

        $orderId = (int) DB::table('distributor_sales_orders')->value('id');
        $this->actingAs($f['creator'], 'sanctum')->postJson('/api/v1/businesses/'.$f['business'].'/distributor-sales/orders/'.$orderId.'/cancel', [])
            ->assertOk()->assertJsonPath('order.status', 'cancelled');

        $this->assertDatabaseHas('distributor_retailers', ['id' => $f['retailer'], 'credit_reserved_minor' => 0]);
        $this->assertDatabaseHas('warehouse_stocks', ['warehouse_id' => $f['warehouse'], 'product_id' => $f['product'], 'quantity' => 25]);
    }

    public function test_credit_facility_changes_are_audited_and_cannot_reduce_below_reserved_exposure(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $orderId = $this->createOrder($f, 'credit', 3);

        $this->actingAs($f['approver'], 'sanctum')->putJson($base.'/retailers/'.$f['retailer'].'/credit-facility', [
            'credit_limit_minor' => 20000, 'credit_currency' => 'CNY',
            'payment_terms' => 'net_30', 'note' => 'Reduce limit below reserved amount.',
        ])->assertUnprocessable();

        $this->actingAs($f['approver'], 'sanctum')->putJson($base.'/retailers/'.$f['retailer'].'/credit-facility', [
            'credit_limit_minor' => 75000, 'credit_currency' => 'CNY',
            'payment_terms' => 'net_30', 'note' => 'Approved increase after account review.',
        ])->assertOk();

        $this->assertDatabaseHas('distributor_retailer_credit_facility_audits', [
            'retailer_link_id' => $f['retailer'],
            'previous_limit_minor' => 50000,
            'new_limit_minor' => 75000,
            'change_note' => 'Approved increase after account review.',
            'changed_by' => $f['approver']->id,
        ]);
        $this->assertDatabaseHas('distributor_sales_orders', ['id' => $orderId, 'status' => 'draft']);
    }

    public function test_order_creator_cannot_approve_own_order_and_dispatch_requires_approval(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $orderId = $this->createOrder($f, 'prepaid', 2);

        $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/approve', [])->assertForbidden();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/dispatch', [])->assertStatus(409);
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/approve', [])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/dispatch', [])->assertUnprocessable();
        $this->assertDatabaseHas('warehouse_stocks', ['warehouse_id' => $f['warehouse'], 'product_id' => $f['product'], 'quantity' => 25]);
    }

    public function test_retailer_can_view_only_its_own_wholesale_orders_and_reorder_a_dispatched_order(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $orderId = $this->createOrder($f, 'prepaid', 2);

        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/approve', [])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/confirm-prepayment', [
            'amount_minor' => 20000, 'payment_channel' => 'bank_transfer', 'payment_reference' => 'RETAILER-ORDER-001',
        ])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/dispatch', [])->assertOk();

        $retailerBase = '/api/v1/businesses/'.$f['retailerBusiness'].'/retailer-wholesale';
        $this->actingAs($f['retailerUser'], 'sanctum')->getJson($retailerBase.'/orders')
            ->assertOk()
            ->assertJsonPath('orders.data.0.id', $orderId)
            ->assertJsonPath('distributors.0.id', $f['retailer']);

        $response = $this->actingAs($f['retailerUser'], 'sanctum')->postJson($retailerBase.'/orders/'.$orderId.'/reorder', []);
        $response->assertCreated()->assertJsonPath('order.status', 'draft')
            ->assertJsonPath('order.payment_type', 'prepaid')
            ->assertJsonPath('order.items.0.quantity', 2);

        $this->assertDatabaseHas('distributor_sales_orders', [
            'id' => $response->json('order.id'),
            'retailer_link_id' => $f['retailer'],
            'distributor_business_id' => $f['business'],
            'status' => 'draft',
        ]);
    }

    public function test_retailer_wholesale_statement_exposes_only_its_linked_credit_ledger_entries(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $orderId = $this->createOrder($f, 'credit', 2);

        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/approve', [])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/dispatch', [])->assertOk();

        $response = $this->actingAs($f['retailerUser'], 'sanctum')
            ->getJson('/api/v1/businesses/'.$f['retailerBusiness'].'/retailer-wholesale/orders')
            ->assertOk()
            ->assertJsonPath('credit_ledger.0.entry_type', 'order_debit')
            ->assertJsonPath('credit_ledger.0.amount_minor', 20000)
            ->assertJsonPath('credit_ledger.0.order_number', DB::table('distributor_sales_orders')->where('id', $orderId)->value('order_number'));

        $this->assertSame($f['retailer'], $response->json('credit_ledger.0.retailer_link_id'));
    }


    public function test_distributor_financial_summary_separates_gross_sales_prepaid_confirmations_and_credit_exposure(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';

        $prepaidOrder = $this->createOrder($f, 'prepaid', 2);
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$prepaidOrder.'/approve', [])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$prepaidOrder.'/confirm-prepayment', [
            'amount_minor' => 20000,
            'payment_channel' => 'bank_transfer',
            'payment_reference' => 'FINANCE-PREPAID-001',
        ])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$prepaidOrder.'/dispatch', [])->assertOk();

        $creditOrder = $this->createOrder($f, 'credit', 1);
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$creditOrder.'/approve', [])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$creditOrder.'/dispatch', [])->assertOk();

        $this->actingAs($f['approver'], 'sanctum')->getJson($base.'/financial-summary')
            ->assertOk()
            ->assertJsonPath('sales_by_currency.0.currency_code', 'CNY')
            ->assertJsonPath('sales_by_currency.0.dispatched_orders', 2)
            ->assertJsonPath('sales_by_currency.0.gross_sales_minor', 30000)
            ->assertJsonPath('sales_by_currency.0.manually_confirmed_prepaid_minor', 20000)
            ->assertJsonPath('credit_by_currency.0.outstanding_credit_minor', 10000)
            ->assertJsonPath('credit_by_currency.0.reserved_credit_minor', 0);
    }


    public function test_distributor_expenses_are_tenant_scoped_and_post_to_ledger_on_approval(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-finance';
        $response = $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/expenses', [
            'category' => 'logistics',
            'description' => 'Local wholesale delivery cost',
            'vendor_name' => 'Yiwu Courier',
            'amount_minor' => 5000,
            'currency_code' => 'CNY',
            'reference' => 'DIST-EXP-001',
            'expense_date' => now()->toDateString(),
            'evidence_note' => 'Courier invoice received.',
        ])->assertCreated()->assertJsonPath('expense.status', 'pending_review');

        $expenseId = (int) $response->json('expense.id');
        $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/expenses/'.$expenseId.'/review', [
            'decision' => 'approved', 'note' => 'I submitted this expense myself.',
        ])->assertForbidden();

        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/expenses/'.$expenseId.'/review', [
            'decision' => 'approved', 'note' => 'Invoice reviewed and amount verified.',
        ])->assertOk()->assertJsonPath('expense.status', 'approved');

        $this->assertDatabaseHas('payment_ledger_journals', [
            'source_type' => 'operating_expense_approval',
            'source_id' => $expenseId,
            'status' => 'posted',
            'currency_code' => 'CNY',
        ]);
        $this->assertDatabaseHas('payment_ledger_postings', [
            'account_code' => 'operating_expense_logistics',
            'direction' => 'debit',
            'amount_minor' => 5000,
            'currency_code' => 'CNY',
        ]);

        $this->actingAs($f['approver'], 'sanctum')->getJson($base.'/expenses')
            ->assertOk()->assertJsonPath('expenses.data.0.id', $expenseId);
        $this->actingAs($f['approver'], 'sanctum')->getJson($base.'/profit-loss')
            ->assertOk()->assertJsonPath('statements.0.recognised_operating_expense_minor', 5000);
    }

    public function test_dispatch_with_insufficient_warehouse_stock_is_atomic(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/distributor-sales';
        $orderId = $this->createOrder($f, 'prepaid', 30);
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/approve', [])->assertOk();
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/confirm-prepayment', [
            'amount_minor' => 300000, 'payment_channel' => 'bank_transfer', 'payment_reference' => 'BANK-REF-001',
        ])->assertOk()->assertJsonPath('order.payment_status', 'manual_confirmed');
        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/orders/'.$orderId.'/dispatch', [])->assertUnprocessable();

        $this->assertDatabaseHas('distributor_sales_orders', ['id' => $orderId, 'status' => 'approved']);
        $this->assertDatabaseHas('warehouse_stocks', ['warehouse_id' => $f['warehouse'], 'product_id' => $f['product'], 'quantity' => 25]);
        $this->assertDatabaseMissing('warehouse_movements', ['reference' => DB::table('distributor_sales_orders')->where('id', $orderId)->value('order_number'), 'movement_type' => 'dispatch']);
    }

    public function test_distributor_finance_read_endpoints_require_expenses_view_permission(): void
    {
        $f = $this->fixture();
        $permissionId = Permission::query()->where('code', 'expenses.view')->value('id');
        $f['role']->permissions()->detach($permissionId);

        $base = '/api/v1/businesses/'.$f['business'].'/distributor-finance';
        $this->actingAs($f['approver'], 'sanctum')->getJson($base.'/expenses')->assertForbidden();
        $this->actingAs($f['approver'], 'sanctum')->getJson($base.'/profit-loss')->assertForbidden();
        $this->actingAs($f['approver'], 'sanctum')->getJson($base.'/supplier-payables')->assertForbidden();
    }
}

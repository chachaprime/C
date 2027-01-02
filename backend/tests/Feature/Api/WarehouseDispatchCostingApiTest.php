<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\InventoryCostLayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WarehouseDispatchCostingApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(int $stock = 10): array
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Stock Manager', 'code' => 'stock-manager']);
        $business = Business::query()->create([
            'name' => 'Costing Business', 'slug' => 'costing-business-'.uniqid(),
            'business_type' => 'seller', 'status' => 'active', 'created_by' => $user->id,
        ]);
        $business->members()->attach($user->id, [
            'role_id' => $role->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $permission = Permission::query()->create([
            'name' => 'Manage inventory', 'code' => 'inventory.manage', 'module' => 'inventory',
        ]);
        $role->permissions()->attach($permission->id);
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Costed Item',
            'slug' => 'costed-item-'.uniqid(), 'currency_code' => 'USD',
            'price' => 25, 'stock_quantity' => $stock, 'status' => 'active',
        ]);
        $warehouse = Warehouse::query()->create([
            'business_id' => $business->id, 'name' => 'Costing Warehouse',
            'code' => 'COST-WH', 'is_active' => true,
        ]);
        WarehouseStock::query()->create([
            'warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => $stock,
        ]);

        return compact('user', 'business', 'product', 'warehouse');
    }

    private function addCostLayer(array $f, string $currency, int $quantity, int $unitCost, string $date, ?int $variantId = null): InventoryCostLayer
    {
        $now = now();
        $supplier = DB::table('suppliers')->insertGetId([
            'business_id' => $f['business']->id, 'supplier_code' => 'SUP-'.strtoupper(uniqid()),
            'name' => 'Cost Supplier', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $po = DB::table('purchase_orders')->insertGetId([
            'business_id' => $f['business']->id, 'supplier_id' => $supplier,
            'warehouse_id' => $f['warehouse']->id, 'po_number' => 'PO-'.strtoupper(uniqid()),
            'currency_code' => $currency, 'status' => 'received', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $poItem = DB::table('purchase_order_items')->insertGetId([
            'purchase_order_id' => $po, 'product_id' => $f['product']->id,
            'product_variant_id' => $variantId, 'ordered_quantity' => $quantity, 'received_quantity' => $quantity,
            'unit_cost_minor' => $unitCost, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $invoice = DB::table('supplier_invoices')->insertGetId([
            'business_id' => $f['business']->id, 'supplier_id' => $supplier,
            'purchase_order_id' => $po, 'invoice_number' => 'INV-'.strtoupper(uniqid()),
            'currency_code' => $currency, 'total_minor' => $quantity * $unitCost,
            'paid_minor' => 0, 'invoice_date' => $date, 'status' => 'approved',
            'created_by' => $f['user']->id, 'reviewed_by' => $f['user']->id,
            'reviewed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $invoiceItem = DB::table('supplier_invoice_items')->insertGetId([
            'supplier_invoice_id' => $invoice, 'purchase_order_item_id' => $poItem,
            'quantity_invoiced' => $quantity, 'unit_cost_minor' => $unitCost,
            'line_total_minor' => $quantity * $unitCost, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return InventoryCostLayer::query()->create([
            'business_id' => $f['business']->id, 'warehouse_id' => $f['warehouse']->id,
            'product_id' => $f['product']->id, 'product_variant_id' => $variantId, 'supplier_invoice_id' => $invoice,
            'supplier_invoice_item_id' => $invoiceItem, 'currency_code' => $currency,
            'quantity_received' => $quantity, 'quantity_remaining' => $quantity,
            'unit_cost_minor' => $unitCost, 'remaining_value_minor' => $quantity * $unitCost,
            'received_at' => $date,
        ]);
    }

    public function test_dispatch_consumes_fifo_cost_layer_and_posts_balanced_cogs_journal(): void
    {
        $f = $this->fixture();
        $old = $this->addCostLayer($f, 'USD', 4, 1000, '2026-01-01');
        $new = $this->addCostLayer($f, 'USD', 4, 1500, '2026-02-01');
        $url = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/products/'.$f['product']->id.'/movement';

        $response = $this->actingAs($f['user'])->postJson($url, [
            'movement_type' => 'dispatch', 'quantity' => 5, 'reference' => 'SHIP-100',
        ])->assertOk()->assertJsonPath('costing.costed_quantity', 5)
            ->assertJsonPath('costing.uncosted_quantity', 0)
            ->assertJsonPath('costing.cogs_by_currency.0.currency_code', 'USD')
            ->assertJsonPath('costing.cogs_by_currency.0.amount_minor', 5500);

        $movementId = $response->json('movement.id');
        $this->assertSame(0, (int) $old->fresh()->quantity_remaining);
        $this->assertSame(3, (int) $new->fresh()->quantity_remaining);
        $this->assertDatabaseHas('payment_ledger_journals', [
            'source_type' => 'warehouse_dispatch_cogs', 'source_id' => $movementId,
            'currency_code' => 'USD', 'status' => 'posted',
        ]);
        $this->assertDatabaseHas('payment_ledger_postings', [
            'account_code' => 'cost_of_goods_sold', 'direction' => 'debit',
            'amount_minor' => 5500, 'currency_code' => 'USD',
        ]);
        $this->assertDatabaseHas('payment_ledger_postings', [
            'account_code' => 'inventory_asset', 'direction' => 'credit',
            'amount_minor' => 5500, 'currency_code' => 'USD',
        ]);
        $this->assertSame(5, (int) $f['warehouse']->stocks()->where('product_id', $f['product']->id)->value('quantity'));

        $returnUrl = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/returns';
        $this->actingAs($f['user'])->postJson($returnUrl, [
            'original_dispatch_movement_id' => $movementId,
            'quantity' => 2,
            'return_reference' => 'RETURN-100',
            'notes' => 'Customer returned two units.',
        ])->assertCreated()->assertJsonPath('costing.costed_quantity', 2)
            ->assertJsonPath('costing.uncosted_quantity', 0)
            ->assertJsonPath('costing.cogs_reversal_by_currency.0.amount_minor', 2000);

        $this->assertSame(2, (int) $old->fresh()->quantity_remaining);
        $this->assertSame(7, (int) $f['warehouse']->stocks()->where('product_id', $f['product']->id)->value('quantity'));
        $this->assertDatabaseHas('payment_ledger_postings', [
            'account_code' => 'inventory_asset', 'direction' => 'debit',
            'amount_minor' => 2000, 'currency_code' => 'USD',
        ]);
        $this->assertDatabaseHas('payment_ledger_postings', [
            'account_code' => 'cost_of_goods_sold', 'direction' => 'credit',
            'amount_minor' => 2000, 'currency_code' => 'USD',
        ]);
        $this->actingAs($f['user'])->postJson($returnUrl, [
            'original_dispatch_movement_id' => $movementId,
            'quantity' => 4,
            'return_reference' => 'RETURN-OVER',
        ])->assertUnprocessable();
    }

    public function test_dispatch_skips_expired_batches_and_consumes_next_valid_expiry_first(): void
    {
        $f = $this->fixture(8);
        $expired = DB::table('warehouse_stock_batches')->insertGetId([
            'business_id' => $f['business']->id, 'warehouse_id' => $f['warehouse']->id,
            'product_id' => $f['product']->id, 'batch_number' => 'EXPIRED-LOT',
            'expiry_date' => now()->subDay()->toDateString(), 'quantity_received' => 3,
            'quantity_remaining' => 3, 'received_at' => now()->subMonths(2),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $valid = DB::table('warehouse_stock_batches')->insertGetId([
            'business_id' => $f['business']->id, 'warehouse_id' => $f['warehouse']->id,
            'product_id' => $f['product']->id, 'batch_number' => 'VALID-LOT',
            'expiry_date' => now()->addDays(5)->toDateString(), 'quantity_received' => 5,
            'quantity_remaining' => 5, 'received_at' => now()->subMonth(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $url = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/products/'.$f['product']->id.'/movement';

        $this->actingAs($f['user'])->postJson($url, [
            'movement_type' => 'dispatch', 'quantity' => 4, 'reference' => 'FEFO-VALIDATION',
        ])->assertOk()
            ->assertJsonPath('batch_allocations.0.batch_number', 'VALID-LOT')
            ->assertJsonPath('batch_allocations.0.quantity', 4);

        $this->assertSame(3, (int) DB::table('warehouse_stock_batches')->where('id', $expired)->value('quantity_remaining'));
        $this->assertSame(1, (int) DB::table('warehouse_stock_batches')->where('id', $valid)->value('quantity_remaining'));
    }

    public function test_dispatch_marks_legacy_unpriced_quantity_without_inventing_cogs(): void
    {
        $f = $this->fixture();
        $this->addCostLayer($f, 'USD', 2, 900, '2026-01-01');
        $url = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/products/'.$f['product']->id.'/movement';

        $this->actingAs($f['user'])->postJson($url, [
            'movement_type' => 'dispatch', 'quantity' => 4,
        ])->assertOk()->assertJsonPath('costing.costed_quantity', 2)
            ->assertJsonPath('costing.uncosted_quantity', 2)
            ->assertJsonPath('costing.cogs_by_currency.0.amount_minor', 1800);
    }


    public function test_variant_dispatch_consumes_variant_fifo_layers_and_posts_cogs(): void
    {
        $f = $this->fixture();
        $variant = $f['product']->variants()->create([
            'name' => 'Blue / Large', 'sku' => 'COST-VARIANT-01',
            'attributes' => ['Color' => 'Blue', 'Size' => 'L'],
            'stock_quantity' => 6, 'is_active' => true,
        ]);
        DB::table('warehouse_stocks')->where('warehouse_id', $f['warehouse']->id)
            ->where('product_id', $f['product']->id)->update(['quantity' => 4]);
        DB::table('products')->where('id', $f['product']->id)->update(['stock_quantity' => 10]);
        DB::table('warehouse_variant_stocks')->insert([
            'warehouse_id' => $f['warehouse']->id, 'product_id' => $f['product']->id,
            'product_variant_id' => $variant->id, 'quantity' => 6,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->addCostLayer($f, 'USD', 6, 800, '2026-01-15', $variant->id);
        $url = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id
            .'/products/'.$f['product']->id.'/variants/'.$variant->id.'/movement';

        $response = $this->actingAs($f['user'])->postJson($url, [
            'movement_type' => 'dispatch', 'quantity' => 2,
        ])->assertOk()->assertJsonPath('costing.costed_quantity', 2)
            ->assertJsonPath('costing.cogs_by_currency.0.amount_minor', 1600);

        $this->assertSame(4, (int) $variant->fresh()->stock_quantity);
        $this->assertDatabaseHas('inventory_cost_layers', [
            'product_variant_id' => $variant->id, 'quantity_remaining' => 4,
            'remaining_value_minor' => 3200,
        ]);
        $this->assertDatabaseHas('payment_ledger_journals', [
            'source_type' => 'warehouse_dispatch_cogs',
            'source_id' => $response->json('movement.id'),
            'currency_code' => 'USD',
        ]);

        $returnUrl = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/returns';
        $this->actingAs($f['user'])->postJson($returnUrl, [
            'original_dispatch_movement_id' => $response->json('movement.id'),
            'quantity' => 1,
            'return_reference' => 'VARIANT-RETURN-01',
        ])->assertCreated()->assertJsonPath('costing.cogs_reversal_by_currency.0.amount_minor', 800);
        $this->assertSame(5, (int) $variant->fresh()->stock_quantity);
        $this->assertDatabaseHas('inventory_cost_layers', [
            'product_variant_id' => $variant->id, 'quantity_remaining' => 5,
            'remaining_value_minor' => 4000,
        ]);
    }

    public function test_dispatch_refuses_to_mix_cost_layers_from_different_currencies(): void
    {
        $f = $this->fixture();
        $this->addCostLayer($f, 'USD', 2, 1000, '2026-01-01');
        $this->addCostLayer($f, 'CNY', 2, 700, '2026-02-01');
        $url = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/products/'.$f['product']->id.'/movement';

        $this->actingAs($f['user'])->postJson($url, [
            'movement_type' => 'dispatch', 'quantity' => 4,
        ])->assertUnprocessable();

        $this->assertSame(10, (int) $f['product']->fresh()->stock_quantity);
        $this->assertDatabaseCount('warehouse_movements', 0);
        $this->assertDatabaseCount('inventory_cost_consumptions', 0);
    }
    public function test_customer_return_is_quarantined_until_inspection_approval(): void
    {
        $f = $this->fixture(10);
        $dispatchUrl = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/products/'.$f['product']->id.'/movement';
        $dispatch = $this->actingAs($f['user'])->postJson($dispatchUrl, [
            'movement_type' => 'dispatch', 'quantity' => 3, 'reference' => 'RETURN-INSPECT-SHIP',
        ])->assertOk();
        $inspectionUrl = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/return-inspections';
        $this->actingAs($f['user'])->postJson($inspectionUrl, [
            'original_dispatch_movement_id' => $dispatch->json('movement.id'),
            'quantity' => 2, 'return_reference' => 'RETURN-INSPECT-001',
            'reason' => 'Customer reports packaging damage; inspect contents.',
        ])->assertCreated()->assertJsonPath('inspection.status', 'pending');

        $this->assertSame(7, (int) $f['product']->fresh()->stock_quantity);
        $this->assertSame(7, (int) $f['warehouse']->stocks()->where('product_id', $f['product']->id)->value('quantity'));
        $this->assertDatabaseCount('inventory_dispatch_returns', 0);

        $this->actingAs($f['user'])->postJson($inspectionUrl, [
            'original_dispatch_movement_id' => $dispatch->json('movement.id'),
            'quantity' => 2, 'return_reference' => 'RETURN-INSPECT-002',
            'reason' => 'Second request must exceed remaining dispatch balance.',
        ])->assertUnprocessable();
    }

    public function test_only_inspected_usable_returns_restore_sellable_stock(): void
    {
        $f = $this->fixture(10);
        $approve = Permission::query()->create(['name' => 'Approve inventory', 'code' => 'inventory.approve', 'module' => 'inventory']);
        $role = $f['business']->members()->where('user_id', $f['user']->id)->firstOrFail()->pivot->role_id;
        Role::query()->findOrFail($role)->permissions()->attach($approve->id);
        $dispatchUrl = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/products/'.$f['product']->id.'/movement';
        $dispatch = $this->actingAs($f['user'])->postJson($dispatchUrl, ['movement_type' => 'dispatch', 'quantity' => 3])->assertOk();
        $base = '/api/v1/businesses/'.$f['business']->id.'/warehouses/'.$f['warehouse']->id.'/return-inspections';
        $created = $this->actingAs($f['user'])->postJson($base, [
            'original_dispatch_movement_id' => $dispatch->json('movement.id'),
            'quantity' => 2, 'return_reference' => 'INSPECT-RESTOCK-001', 'reason' => 'Customer return for inspection.',
        ])->assertCreated();
        $this->actingAs($f['user'])->patchJson($base.'/'.$created->json('inspection.id').'/review', [
            'decision' => 'restock', 'condition' => 'sealed',
        ])->assertOk()->assertJsonPath('inspection.status', 'restocked');

        $this->assertSame(9, (int) $f['product']->fresh()->stock_quantity);
        $this->assertSame(9, (int) $f['warehouse']->stocks()->where('product_id', $f['product']->id)->value('quantity'));
        $this->assertDatabaseHas('inventory_dispatch_returns', [
            'original_dispatch_movement_id' => $dispatch->json('movement.id'), 'quantity_returned' => 2,
        ]);
    }

}

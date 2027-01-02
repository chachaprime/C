<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DistributorProcurementApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $now = now();
        $role = Role::query()->create(['name' => 'Distributor', 'code' => 'distributor']);
        $permissions = collect([
            ['name' => 'View procurement', 'code' => 'procurement.view'],
            ['name' => 'Manage procurement', 'code' => 'procurement.manage'],
            ['name' => 'Approve procurement', 'code' => 'procurement.approve'],
            ['name' => 'Manage inventory', 'code' => 'inventory.manage'],
        ])->map(fn (array $permission) => Permission::query()->create([...$permission, 'module' => 'procurement']));
        $role->permissions()->attach($permissions->pluck('id'));

        $business = DB::table('businesses')->insertGetId([
            'name' => 'Distributor Business', 'slug' => 'distributor-'.uniqid(),
            'business_type' => 'distributor', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherBusiness = DB::table('businesses')->insertGetId([
            'name' => 'Other Distributor', 'slug' => 'other-distributor-'.uniqid(),
            'business_type' => 'distributor', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $creator = User::factory()->create();
        $approver = User::factory()->create();
        foreach ([$creator, $approver] as $user) {
            DB::table('business_members')->insert([
                'business_id' => $business, 'user_id' => $user->id, 'role_id' => $role->id,
                'status' => 'active', 'joined_at' => $now,
            ]);
        }

        $warehouse = DB::table('warehouses')->insertGetId([
            'business_id' => $business, 'name' => 'Distributor Main Warehouse',
            'code' => 'DIST-MAIN', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $product = DB::table('products')->insertGetId([
            'business_id' => $business, 'name' => 'Wholesale Carton',
            'slug' => 'wholesale-carton-'.uniqid(), 'sku' => 'DIST-001',
            'currency_code' => 'USD', 'price' => 30, 'stock_quantity' => 0,
            'minimum_order_quantity' => 1, 'status' => 'active', 'is_featured' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $supplier = DB::table('suppliers')->insertGetId([
            'business_id' => $business, 'supplier_code' => 'FACTORY-001',
            'name' => 'Verified Factory', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $otherSupplier = DB::table('suppliers')->insertGetId([
            'business_id' => $otherBusiness, 'supplier_code' => 'OTHER-001',
            'name' => 'Other Business Factory', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return compact('creator', 'approver', 'business', 'otherBusiness', 'warehouse', 'product', 'supplier', 'otherSupplier', 'role');
    }

    public function test_distributor_can_create_approve_and_receive_a_business_scoped_purchase_order(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/procurement';

        $created = $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/purchase-orders', [
            'supplier_id' => $f['supplier'], 'warehouse_id' => $f['warehouse'],
            'currency_code' => 'USD',
            'items' => [['product_id' => $f['product'], 'ordered_quantity' => 9, 'unit_cost_minor' => 1800]],
        ])->assertCreated()->assertJsonPath('purchase_order.status', 'draft');

        $poId = $created->json('purchase_order.id');
        $itemId = $created->json('purchase_order.items.0.id');

        $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/purchase-orders/'.$poId.'/approve', [
            'note' => 'Purchase order approval review.',
        ])->assertForbidden();

        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/purchase-orders/'.$poId.'/approve', [
            'note' => 'Supplier and quantities independently verified.',
        ])->assertOk()->assertJsonPath('purchase_order.status', 'approved');

        $this->actingAs($f['approver'], 'sanctum')->postJson($base.'/purchase-orders/'.$poId.'/goods-receipts', [
            'supplier_delivery_reference' => 'FACTORY-DEL-001',
            'items' => [['purchase_order_item_id' => $itemId, 'quantity_received' => 6, 'batch_number' => 'DIST-BATCH-001']],
        ])->assertCreated()->assertJsonPath('goods_receipt.items.0.quantity_received', 6);

        $this->assertDatabaseHas('purchase_orders', ['id' => $poId, 'status' => 'partially_received']);
        $this->assertDatabaseHas('warehouse_stocks', ['warehouse_id' => $f['warehouse'], 'product_id' => $f['product'], 'quantity' => 6]);
        $this->assertDatabaseHas('products', ['id' => $f['product'], 'stock_quantity' => 6]);
        $this->assertDatabaseHas('warehouse_movements', ['movement_type' => 'receive', 'quantity_change' => 6]);
        $this->assertDatabaseHas('warehouse_stock_batches', ['batch_number' => 'DIST-BATCH-001', 'quantity_remaining' => 6]);
    }

    public function test_distributor_cannot_purchase_from_another_business_supplier_or_access_another_business_order(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/procurement';

        $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/purchase-orders', [
            'supplier_id' => $f['otherSupplier'], 'warehouse_id' => $f['warehouse'],
            'currency_code' => 'USD',
            'items' => [['product_id' => $f['product'], 'ordered_quantity' => 1, 'unit_cost_minor' => 100]],
        ])->assertNotFound();

        $otherPo = DB::table('purchase_orders')->insertGetId([
            'business_id' => $f['otherBusiness'], 'supplier_id' => $f['otherSupplier'],
            'warehouse_id' => DB::table('warehouses')->insertGetId([
                'business_id' => $f['otherBusiness'], 'name' => 'Other Warehouse', 'code' => 'OTHER-WH',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]),
            'po_number' => 'OTHER-PO-001', 'currency_code' => 'USD', 'status' => 'draft',
            'created_by' => $f['creator']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/purchase-orders/'.$otherPo.'/approve', [
            'note' => 'Attempt cross-business approval.',
        ])->assertNotFound();
    }

    public function test_distributor_supplier_registration_is_pending_review_and_scoped_to_its_business(): void
    {
        $f = $this->fixture();
        $base = '/api/v1/businesses/'.$f['business'].'/procurement';

        $this->actingAs($f['creator'], 'sanctum')->postJson($base.'/suppliers', [
            'supplier_code' => 'NEW-FACTORY', 'name' => 'New Factory',
            'country_code' => 'CN', 'email' => 'factory@example.test',
        ])->assertCreated()->assertJsonPath('supplier.status', 'pending_review');

        $this->assertDatabaseHas('suppliers', [
            'business_id' => $f['business'], 'supplier_code' => 'NEW-FACTORY', 'status' => 'pending_review',
        ]);
    }

    public function test_distributor_procurement_read_endpoints_require_procurement_view_permission(): void
    {
        $f = $this->fixture();
        $permissionId = Permission::query()->where('code', 'procurement.view')->value('id');
        $f['role']->permissions()->detach($permissionId);

        $base = '/api/v1/businesses/'.$f['business'].'/procurement';
        $this->actingAs($f['creator'], 'sanctum')->getJson($base.'/suppliers')->assertForbidden();
        $this->actingAs($f['creator'], 'sanctum')->getJson($base.'/purchase-orders')->assertForbidden();
    }
}

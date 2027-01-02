<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminOrderBatchTraceabilityApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], [
            'name' => 'Super Admin', 'guard_name' => 'web', 'is_system' => true,
        ]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_super_admin_can_view_order_dispatch_batch_allocations(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create();
        $business = Business::query()->create([
            'name' => 'Traceability Seller', 'slug' => 'traceability-seller',
            'business_type' => 'seller', 'status' => 'active',
        ]);
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Traceable Product',
            'slug' => 'traceable-product', 'sku' => 'TRACE-001',
            'currency_code' => 'PKR', 'price' => 100, 'stock_quantity' => 8, 'status' => 'active',
        ]);
        $warehouse = Warehouse::query()->create([
            'business_id' => $business->id, 'name' => 'Traceability Warehouse',
            'code' => 'TRACE-WH', 'is_active' => true,
        ]);
        $order = $customer->orders()->create([
            'order_number' => 'CH-TRACE-001', 'status' => 'pending',
            'payment_status' => 'unpaid', 'payment_method' => 'cod',
            'currency_code' => 'PKR', 'subtotal' => 200, 'shipping_total' => 0,
            'tax_total' => 0, 'grand_total' => 200,
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
        $order->items()->create([
            'product_id' => $product->id, 'business_id' => $business->id,
            'fulfillment_warehouse_id' => $warehouse->id,
            'product_name' => $product->name, 'product_sku' => $product->sku,
            'quantity' => 2, 'unit_price' => 100, 'line_total' => 200,
        ]);
        WarehouseMovement::query()->create([
            'business_id' => $business->id, 'warehouse_id' => $warehouse->id,
            'product_id' => $product->id, 'user_id' => $admin->id,
            'movement_type' => 'dispatch', 'quantity_change' => -2,
            'quantity_before' => 8, 'quantity_after' => 6,
            'reference' => 'ORDER-'.$order->order_number,
            'notes' => 'Customer checkout branch reservation. | Batch allocation: [{"batch_number":"LOT-FEFO-01","quantity":2}]',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/orders/'.$order->id.'/batch-traceability')
            ->assertOk()
            ->assertJsonPath('order_number', 'CH-TRACE-001')
            ->assertJsonPath('dispatch_movements.0.quantity_dispatched', 2)
            ->assertJsonPath('dispatch_movements.0.batch_allocations.0.batch_number', 'LOT-FEFO-01')
            ->assertJsonPath('dispatch_movements.0.batch_allocations.0.quantity', 2);
    }

    public function test_non_admin_cannot_view_order_batch_traceability(): void
    {
        $customer = User::factory()->create();
        $order = $customer->orders()->create([
            'order_number' => 'CH-TRACE-PRIVATE', 'status' => 'pending',
            'payment_status' => 'unpaid', 'payment_method' => 'cod',
            'currency_code' => 'PKR', 'subtotal' => 100, 'shipping_total' => 0,
            'tax_total' => 0, 'grand_total' => 100,
            'shipping_address' => ['country' => 'Pakistan'],
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/orders/'.$order->id.'/batch-traceability')
            ->assertForbidden();
    }
}

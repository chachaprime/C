<?php

namespace Tests\\Feature\\Api;

use App\\Models\\Business;
use App\\Models\\Permission;
use App\\Models\\Product;
use App\\Models\\Role;
use App\\Models\\User;
use App\\Models\\Warehouse;
use App\\Models\\WarehouseStock;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class WarehouseSerialRegistryApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(int $quantity = 5): array
    {
        $user = User::factory()->create();
        $role = Role::query()->create(['name' => 'Serial Manager', 'code' => 'serial-manager']);
        $business = Business::query()->create([
            'name' => 'Serial Business', 'slug' => 'serial-business-'.uniqid(),
            'business_type' => 'seller', 'status' => 'active', 'created_by' => $user->id,
        ]);
        $business->members()->attach($user->id, ['role_id' => $role->id, 'status' => 'active', 'joined_at' => now()]);
        $permissions = collect([
            ['name' => 'View inventory', 'code' => 'inventory.view'],
            ['name' => 'Manage inventory', 'code' => 'inventory.manage'],
        ])->map(fn ($permission) => Permission::query()->create([...$permission, 'module' => 'inventory']));
        $role->permissions()->attach($permissions->pluck('id')->all());
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Serialized Device',
            'slug' => 'serialized-device-'.uniqid(), 'currency_code' => 'USD',
            'price' => 20, 'stock_quantity' => $quantity, 'status' => 'active',
        ]);
        $warehouse = Warehouse::query()->create([
            'business_id' => $business->id, 'name' => 'Serial Warehouse',
            'code' => 'SERIAL-WH', 'is_active' => true,
        ]);
        WarehouseStock::query()->create(['warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => $quantity]);

        return compact('user', 'role', 'business', 'product', 'warehouse');
    }

    public function test_manager_can_register_existing_stock_serials_without_changing_stock_quantity(): void
    {
        $f = $this->fixture(3);
        $url = '/api/v1/businesses/'.$f['business']->id.'/warehouses/serials/register-opening-stock';

        $this->actingAs($f['user'])->postJson($url, [
            'warehouse_id' => $f['warehouse']->id,
            'product_id' => $f['product']->id,
            'serial_numbers' => ['SN-001', 'SN-002'],
            'reference' => 'OPENING-COUNT-01',
        ])->assertCreated()->assertJsonPath('registered_count', 2);

        $this->assertDatabaseCount('warehouse_serial_units', 2);
        $this->assertDatabaseHas('warehouse_serial_units', [
            'business_id' => $f['business']->id, 'serial_number' => 'SN-001',
            'warehouse_id' => $f['warehouse']->id, 'status' => 'in_stock',
        ]);
        $this->assertDatabaseHas('warehouse_serial_events', [
            'event_type' => 'opening_balance_registered', 'reference' => 'OPENING-COUNT-01',
        ]);
        $this->assertSame(3, (int) $f['product']->fresh()->stock_quantity);
        $this->assertSame(3, (int) $f['warehouse']->stocks()->where('product_id', $f['product']->id)->value('quantity'));
    }

    public function test_serial_number_is_unique_across_business_and_registration_cannot_exceed_stock(): void
    {
        $f = $this->fixture(2);
        $url = '/api/v1/businesses/'.$f['business']->id.'/warehouses/serials/register-opening-stock';
        $payload = [
            'warehouse_id' => $f['warehouse']->id,
            'product_id' => $f['product']->id,
            'serial_numbers' => ['SN-DUP'],
        ];

        $this->actingAs($f['user'])->postJson($url, $payload)->assertCreated();
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->postJson($url, [...$payload, 'serial_numbers' => ['SN-002', 'SN-003']])->assertUnprocessable();

        $this->assertDatabaseCount('warehouse_serial_units', 1);
    }

    public function test_serial_registry_reads_and_writes_require_inventory_permissions(): void
    {
        $f = $this->fixture(2);
        $url = '/api/v1/businesses/'.$f['business']->id.'/warehouses/serials';
        $f['role']->permissions()->detach(Permission::query()->where('code', 'inventory.view')->firstOrFail()->id);
        $this->actingAs($f['user'])->getJson($url)->assertForbidden();

        $f['role']->permissions()->detach(Permission::query()->where('code', 'inventory.manage')->firstOrFail()->id);
        $this->postJson($url.'/register-opening-stock', [
            'warehouse_id' => $f['warehouse']->id,
            'product_id' => $f['product']->id,
            'serial_numbers' => ['SN-LOCKED'],
        ])->assertForbidden();
        $this->assertDatabaseCount('warehouse_serial_units', 0);
    }
}

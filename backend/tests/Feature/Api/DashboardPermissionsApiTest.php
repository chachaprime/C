<?php

namespace Tests\Feature\Api;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPermissionsApiTest extends TestCase
{
    use RefreshDatabase;

    private function makeRole(string $code): Role
    {
        return Role::query()->firstOrCreate(['code' => $code], [
            'name' => ucfirst(str_replace('_', ' ', $code)),
            'guard_name' => 'web',
            'is_system' => true,
        ]);
    }

    private function makePermission(string $code, string $module): Permission
    {
        return Permission::query()->create([
            'name' => ucfirst($module).' access',
            'code' => $code,
            'module' => $module,
            'description' => 'Feature test permission.',
        ]);
    }

    public function test_dashboard_menu_only_includes_modules_the_user_can_view(): void
    {
        $user = User::factory()->create();
        $seller = $this->makeRole('seller');
        $user->roles()->attach($seller->id);

        $productsView = $this->makePermission('products.view', 'products');
        $seller->permissions()->attach($productsView->id);

        $response = $this->actingAs($user)->getJson('/api/v1/dashboard/menus');

        $response->assertOk()
            ->assertJsonPath('default_role', 'seller')
            ->assertJsonFragment(['label' => 'Products'])
            ->assertJsonMissing(['label' => 'Orders']);
    }

    public function test_dashboard_menu_hides_all_protected_items_without_permissions(): void
    {
        $user = User::factory()->create();
        $user->roles()->attach($this->makeRole('seller')->id);

        $response = $this->actingAs($user)->getJson('/api/v1/dashboard/menus');

        $response->assertOk()
            ->assertJsonPath('menus.seller.0.label', 'Overview')
            ->assertJsonPath('menus.seller.0.items.0.label', 'Dashboard')
            ->assertJsonMissing(['label' => 'Products'])
            ->assertJsonMissing(['label' => 'Orders']);
    }

    public function test_unmapped_dashboard_routes_are_hidden_unless_explicitly_permitted(): void
    {
        $user = User::factory()->create();
        $supplier = $this->makeRole('supplier');
        $user->roles()->attach($supplier->id);

        config()->set('dashboard.menus.supplier', [[
            'label' => 'Security regression',
            'items' => [
                ['label' => 'Unmapped feature', 'href' => '/supplier/new-feature'],
                ['label' => 'Explicit feature', 'href' => '/supplier/new-feature', 'permission' => 'support.view'],
            ],
        ]]);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonMissing(['label' => 'Unmapped feature'])
            ->assertJsonMissing(['label' => 'Explicit feature']);

        $support = $this->makePermission('support.view', 'support');
        $supplier->permissions()->attach($support->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['label' => 'Explicit feature'])
            ->assertJsonMissing(['label' => 'Unmapped feature']);
    }

    public function test_supplier_catalog_and_inventory_routes_require_view_permissions(): void
    {
        $user = User::factory()->create();
        $supplier = $this->makeRole('supplier');
        $user->roles()->attach($supplier->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonMissing(['href' => '/supplier/variants'])
            ->assertJsonMissing(['href' => '/supplier/pricing'])
            ->assertJsonMissing(['href' => '/supplier/stock-alerts']);

        $products = $this->makePermission('products.view', 'products');
        $inventory = $this->makePermission('inventory.view', 'inventory');
        $supplier->permissions()->attach([$products->id, $inventory->id]);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/supplier/variants'])
            ->assertJsonFragment(['href' => '/supplier/pricing'])
            ->assertJsonFragment(['href' => '/supplier/stock-alerts']);
    }

    public function test_b2b_buyer_receives_buyer_sourcing_menu_only_with_assigned_permissions(): void
    {
        $user = User::factory()->create();
        $buyer = $this->makeRole('b2b_buyer');
        $user->roles()->attach($buyer->id);

        $products = $this->makePermission('products.view', 'products');
        $rfq = $this->makePermission('rfq.manage', 'b2b');
        $buyer->permissions()->attach([$products->id, $rfq->id]);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonPath('default_role', 'b2b_buyer')
            ->assertJsonFragment(['label' => 'Create RFQ'])
            ->assertJsonFragment(['label' => 'Product Catalogue'])
            ->assertJsonMissing(['label' => 'Payments']);
    }
    public function test_warehouse_operations_menu_requires_inventory_view_permission(): void
    {
        $user = User::factory()->create();
        $warehouse = $this->makeRole('warehouse_manager');
        $user->roles()->attach($warehouse->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonMissing(['href' => '/warehouse/receiving'])
            ->assertJsonMissing(['href' => '/warehouse/dispatch'])
            ->assertJsonMissing(['href' => '/warehouse/transfers']);

        $inventory = $this->makePermission('inventory.view', 'inventory');
        $warehouse->permissions()->attach($inventory->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/warehouse/receiving'])
            ->assertJsonFragment(['href' => '/warehouse/dispatch'])
            ->assertJsonFragment(['href' => '/warehouse/transfers']);
    }

    public function test_factory_production_menu_requires_production_view_permission(): void
    {
        $user = User::factory()->create();
        $factory = $this->makeRole('factory');
        $user->roles()->attach($factory->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonMissing(['href' => '/factory/production'])
            ->assertJsonMissing(['href' => '/factory/materials'])
            ->assertJsonMissing(['href' => '/factory/work-orders']);

        $production = $this->makePermission('production.view', 'production');
        $factory->permissions()->attach($production->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/factory/production'])
            ->assertJsonFragment(['href' => '/factory/materials'])
            ->assertJsonFragment(['href' => '/factory/work-orders']);
    }

    public function test_factory_catalog_procurement_orders_and_dispatch_menus_require_matching_permissions(): void
    {
        $user = User::factory()->create();
        $factory = $this->makeRole('factory');
        $user->roles()->attach($factory->id);

        $response = $this->actingAs($user)->getJson('/api/v1/dashboard/menus')->assertOk();
        foreach ([
            '/factory/products',
            '/factory/wholesale',
            '/factory/quotations',
            '/factory/orders',
            '/factory/dispatch',
        ] as $href) {
            $response->assertJsonMissing(['href' => $href]);
        }

        $permissions = collect([
            ['products.view', 'products'],
            ['procurement.view', 'procurement'],
            ['orders.view', 'orders'],
            ['logistics.view', 'logistics'],
        ])->map(fn (array $permission) => $this->makePermission($permission[0], $permission[1]));
        $factory->permissions()->attach($permissions->pluck('id'));

        $response = $this->actingAs($user)->getJson('/api/v1/dashboard/menus')->assertOk();
        foreach ([
            '/factory/products',
            '/factory/wholesale',
            '/factory/quotations',
            '/factory/orders',
            '/factory/dispatch',
        ] as $href) {
            $response->assertJsonFragment(['href' => $href]);
        }
        $response->assertJsonMissing(['href' => '/factory/finance']);
    }

    public function test_distributor_sales_targets_menu_requires_sales_targets_view_permission(): void
    {
        $user = User::factory()->create();
        $distributor = $this->makeRole('distributor');
        $user->roles()->attach($distributor->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonMissing(['href' => '/distributor/targets']);

        $permission = $this->makePermission('sales_targets.view', 'sales_targets');
        $distributor->permissions()->attach($permission->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/distributor/targets']);
    }

    public function test_distributor_network_procurement_sales_and_finance_menus_require_matching_permissions(): void
    {
        $user = User::factory()->create();
        $distributor = $this->makeRole('distributor');
        $user->roles()->attach($distributor->id);

        $response = $this->actingAs($user)->getJson('/api/v1/dashboard/menus')->assertOk();
        foreach ([
            '/distributor/territories',
            '/distributor/retailers',
            '/distributor/sources',
            '/distributor/orders',
            '/distributor/finance',
        ] as $href) {
            $response->assertJsonMissing(['href' => $href]);
        }

        $permissions = collect([
            ['territories.view', 'territories'],
            ['retailers.view', 'retailers'],
            ['procurement.view', 'procurement'],
            ['orders.view', 'orders'],
            ['finance.view', 'finance'],
        ])->map(fn (array $permission) => $this->makePermission($permission[0], $permission[1]));

        $distributor->permissions()->attach($permissions->pluck('id'));

        $response = $this->actingAs($user)->getJson('/api/v1/dashboard/menus')->assertOk();
        foreach ([
            '/distributor/territories',
            '/distributor/retailers',
            '/distributor/sources',
            '/distributor/orders',
            '/distributor/finance',
        ] as $href) {
            $response->assertJsonFragment(['href' => $href]);
        }
    }

    public function test_franchise_branch_menu_items_require_their_specific_permissions(): void
    {
        $user = User::factory()->create();
        $franchise = $this->makeRole('franchise');
        $user->roles()->attach($franchise->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonMissing(['href' => '/franchise/branches'])
            ->assertJsonMissing(['href' => '/franchise/staff'])
            ->assertJsonMissing(['href' => '/franchise/royalties']);

        $branchView = $this->makePermission('franchise.branches.view', 'franchise.branches');
        $franchise->permissions()->attach($branchView->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/franchise/branches'])
            ->assertJsonFragment(['href' => '/franchise/inventory'])
            ->assertJsonMissing(['href' => '/franchise/staff'])
            ->assertJsonMissing(['href' => '/franchise/royalties']);

        $branchManage = $this->makePermission('franchise.branches.manage', 'franchise.branches');
        $royaltiesView = $this->makePermission('franchise.royalties.view', 'franchise.royalties');
        $franchise->permissions()->attach([$branchManage->id, $royaltiesView->id]);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/franchise/staff'])
            ->assertJsonFragment(['href' => '/franchise/royalties']);
    }

    public function test_franchise_application_compliance_and_royalty_items_require_their_permissions(): void
    {
        $user = User::factory()->create();
        $franchise = $this->makeRole('franchise');
        $user->roles()->attach($franchise->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonMissing(['href' => '/franchise/applications'])
            ->assertJsonMissing(['href' => '/franchise/compliance'])
            ->assertJsonMissing(['href' => '/franchise/royalties']);

        $applications = $this->makePermission('franchise.applications.view', 'franchise.applications');
        $compliance = $this->makePermission('franchise.compliance.view', 'franchise.compliance');
        $royalties = $this->makePermission('franchise.royalties.view', 'franchise.royalties');
        $franchise->permissions()->attach([$applications->id, $compliance->id, $royalties->id]);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/franchise/applications'])
            ->assertJsonFragment(['href' => '/franchise/compliance'])
            ->assertJsonFragment(['href' => '/franchise/royalties'])
            ->assertJsonMissing(['href' => '/franchise/staff']);
    }

    public function test_franchise_branch_manager_only_sees_assigned_branch_operations(): void
    {
        $user = User::factory()->create();
        $manager = $this->makeRole('franchise_branch_manager');
        $user->roles()->attach($manager->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonPath('default_role', 'franchise_branch_manager')
            ->assertJsonMissing(['href' => '/franchise/branches'])
            ->assertJsonMissing(['href' => '/franchise/staff'])
            ->assertJsonMissing(['href' => '/franchise/inventory'])
            ->assertJsonMissing(['href' => '/franchise/compliance'])
            ->assertJsonMissing(['href' => '/franchise/royalties']);

        $branchView = $this->makePermission('franchise.branches.view', 'franchise.branches');
        $manager->permissions()->attach($branchView->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/franchise/branches'])
            ->assertJsonFragment(['href' => '/franchise/staff'])
            ->assertJsonFragment(['href' => '/franchise/inventory'])
            ->assertJsonMissing(['href' => '/franchise/compliance'])
            ->assertJsonMissing(['href' => '/franchise/royalties']);

        $complianceView = $this->makePermission('franchise.compliance.view', 'franchise.compliance');
        $manager->permissions()->attach($complianceView->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonFragment(['href' => '/franchise/compliance'])
            ->assertJsonMissing(['href' => '/franchise/royalties']);
    }

    public function test_super_admin_can_view_all_dashboard_menu_items_without_explicit_permissions(): void
    {
        $user = User::factory()->create();
        $user->roles()->attach($this->makeRole('super_admin')->id);

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonPath('default_role', 'super_admin')
            ->assertJsonFragment(['label' => 'Roles & Permissions'])
            ->assertJsonFragment(['label' => 'Payment Gateways']);
    }

    public function test_super_admin_receives_403_from_rider_only_portal_route(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach($this->makeRole('super_admin')->id);

        $this->actingAs($admin)->getJson('/api/v1/rider/profile')
            ->assertForbidden();
    }

    public function test_only_super_admin_can_read_and_update_role_permissions(): void
    {
        $role = $this->makeRole('seller');
        $permission = $this->makePermission('catalog.view', 'catalog');
        $user = User::factory()->create();
        $user->roles()->attach($this->makeRole('seller')->id);

        $this->actingAs($user)->getJson('/api/v1/admin/access/roles-permissions')
            ->assertForbidden();

        $admin = User::factory()->create();
        $admin->roles()->attach($this->makeRole('super_admin')->id);

        $this->actingAs($admin)->getJson('/api/v1/admin/access/roles-permissions')
            ->assertOk()
            ->assertJsonFragment(['code' => 'catalog.view']);

        $this->actingAs($admin)->putJson("/api/v1/admin/access/roles/{$role->id}/permissions", [
            'permission_ids' => [$permission->id],
        ])->assertOk()->assertJsonPath('role.permissions.0.code', 'catalog.view');
    }

    public function test_super_admin_permissions_cannot_be_restricted_from_role_manager(): void
    {
        $admin = User::factory()->create();
        $superAdmin = $this->makeRole('super_admin');
        $admin->roles()->attach($superAdmin->id);

        $permission = $this->makePermission('catalog.view', 'catalog');

        $this->actingAs($admin)->putJson("/api/v1/admin/access/roles/{$superAdmin->id}/permissions", [
            'permission_ids' => [$permission->id],
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('role_permissions', [
            'role_id' => $superAdmin->id,
            'permission_id' => $permission->id,
        ]);
    }

    public function test_affiliate_and_influencer_receive_separate_dashboard_routes(): void
    {
        $user = User::factory()->create();
        $affiliate = $this->makeRole('affiliate');
        $influencer = $this->makeRole('influencer');
        $user->roles()->attach([$affiliate->id, $influencer->id]);

        foreach ([
            ['people.view', 'people'],
            ['products.view', 'products'],
            ['growth.view', 'growth'],
            ['finance.view', 'finance'],
            ['reports.view', 'reports'],
        ] as [$code, $module]) {
            $permission = $this->makePermission($code, $module);
            $affiliate->permissions()->attach($permission->id);
            $influencer->permissions()->attach($permission->id);
        }

        $this->actingAs($user)->getJson('/api/v1/dashboard/menus')
            ->assertOk()
            ->assertJsonPath('menus.affiliate.0.items.0.href', '/affiliate')
            ->assertJsonPath('menus.influencer.0.items.0.href', '/influencer')
            ->assertJsonFragment(['href' => '/affiliate/links'])
            ->assertJsonFragment(['href' => '/influencer/channels'])
            ->assertJsonFragment(['href' => '/influencer/campaigns']);
    }
}

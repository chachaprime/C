<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            ChachaIdentitySeeder::class,
            WorldLocationSeeder::class,
        ]);

        $superAdmin = Role::query()->updateOrCreate(
            ['code' => 'super_admin'],
            ['name' => 'Super Administrator', 'guard_name' => 'web', 'description' => 'Full platform administration.', 'is_system' => true],
        );

        $logisticsManager = Role::query()->updateOrCreate(
            ['code' => 'logistics_manager'],
            ['name' => 'Logistics Manager', 'guard_name' => 'web', 'description' => 'Manage rider dispatch and delivery operations.', 'is_system' => true],
        );

        Role::query()->updateOrCreate(
            ['code' => 'rider'],
            ['name' => 'Rider', 'guard_name' => 'web', 'description' => 'Fulfil assigned last-mile deliveries.', 'is_system' => true],
        );

        foreach ([
            'admin' => 'Administrator',
            'factory' => 'Factory',
            'supplier' => 'Supplier',
            'distributor' => 'Distributor',
            'seller' => 'Seller / Shop Owner',
            'franchise' => 'Franchise',
            'influencer' => 'Influencer / Affiliate',
            'customer' => 'Customer',
            'warehouse_manager' => 'Warehouse Manager',
            'support_agent' => 'Customer Support',
            'accountant' => 'Accountant',
            'marketing_manager' => 'Marketing Manager',
            'procurement_manager' => 'Procurement Manager',
        ] as $code => $name) {
            Role::query()->updateOrCreate(
                ['code' => $code],
                ['name' => $name, 'guard_name' => 'web', 'description' => 'CHACHA '.$name.' workspace role.', 'is_system' => true],
            );
        }


        $deliveryAssign = Permission::query()->updateOrCreate(
            ['code' => 'delivery.assign'],
            ['name' => 'Assign deliveries', 'module' => 'logistics', 'description' => 'Assign ready orders to riders.'],
        );

        $manageRates = Permission::query()->updateOrCreate(
            ['code' => 'delivery.manage-rates'],
            ['name' => 'Manage delivery rates', 'module' => 'logistics', 'description' => 'Configure country and city delivery charges.'],
        );

        $manageRiders = Permission::query()->updateOrCreate(
            ['code' => 'delivery.manage-riders'],
            ['name' => 'Manage riders', 'module' => 'logistics', 'description' => 'Register, approve and manage rider accounts.'],
        );

        $superAdmin->permissions()->syncWithoutDetaching([$deliveryAssign->id, $manageRiders->id, $manageRates->id]);
        $logisticsManager->permissions()->syncWithoutDetaching([$deliveryAssign->id, $manageRiders->id]);

        // Comprehensive module permissions. Existing role assignments are preserved.
        $permissionDefinitions = [];
        $actions = [
            'view' => 'View',
            'create' => 'Create',
            'edit' => 'Edit',
            'delete' => 'Delete',
            'approve' => 'Approve',
            'export' => 'Export',
        ];
        $modules = [
            'catalog' => 'Product catalogue',
            'orders' => 'Orders and fulfilment',
            'inventory' => 'Inventory and warehouses',
            'finance' => 'Finance and payments',
            'logistics' => 'Logistics and riders',
            'people' => 'Users and access',
            'growth' => 'Marketing and growth',
            'reports' => 'Reports and analytics',
            'procurement' => 'Procurement and sourcing',
            'support' => 'Customer support',
            'settings' => 'Platform settings',
        ];

        foreach ($modules as $module => $label) {
            foreach ($actions as $action => $actionLabel) {
                $permissionDefinitions[$module.'.'.$action] = Permission::query()->updateOrCreate(
                    ['code' => $module.'.'.$action],
                    [
                        'name' => $actionLabel.' '.$label,
                        'module' => $module,
                        'description' => $actionLabel.' access for '.$label.'.',
                    ],
                );
            }
        }

        $roleModules = [
            'admin' => array_keys($modules),
            'factory' => ['catalog', 'orders', 'inventory', 'finance', 'people', 'reports', 'settings', 'procurement'],
            'supplier' => ['catalog', 'orders', 'inventory', 'finance', 'people', 'growth', 'reports', 'support', 'settings'],
            'distributor' => ['catalog', 'orders', 'inventory', 'finance', 'logistics', 'people', 'growth', 'reports', 'support', 'settings', 'procurement'],
            'seller' => ['catalog', 'orders', 'inventory', 'finance', 'people', 'growth', 'reports', 'support', 'settings'],
            'rider' => ['logistics', 'orders', 'support', 'settings'],
            'franchise' => ['catalog', 'orders', 'inventory', 'finance', 'logistics', 'people', 'growth', 'reports', 'support', 'settings'],
            'influencer' => ['catalog', 'orders', 'finance', 'growth', 'reports', 'support', 'settings'],
            'customer' => ['orders', 'finance', 'support', 'settings'],
            'warehouse_manager' => ['inventory', 'orders', 'logistics', 'people', 'reports', 'support', 'settings'],
            'logistics_manager' => ['orders', 'inventory', 'logistics', 'people', 'reports', 'support', 'settings'],
            'support_agent' => ['orders', 'finance', 'support', 'people', 'reports', 'settings'],
            'accountant' => ['orders', 'finance', 'reports', 'settings'],
            'marketing_manager' => ['catalog', 'growth', 'reports', 'settings'],
            'procurement_manager' => ['catalog', 'inventory', 'procurement', 'finance', 'reports', 'settings'],
        ];

        foreach ($roleModules as $roleCode => $moduleCodes) {
            $role = Role::query()->where('code', $roleCode)->first();
            if (! $role) {
                continue;
            }

            $permissionIds = [];
            foreach ($moduleCodes as $moduleCode) {
                foreach (array_keys($actions) as $action) {
                    $permissionIds[] = $permissionDefinitions[$moduleCode.'.'.$action]->id;
                }
            }

            $role->permissions()->syncWithoutDetaching($permissionIds);
        }

        $superAdmin->permissions()->syncWithoutDetaching(
            collect($permissionDefinitions)->pluck('id')->all()
        );

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);
    }
}

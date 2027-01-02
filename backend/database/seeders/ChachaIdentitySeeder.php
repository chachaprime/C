<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ChachaIdentitySeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $roles = [
                'super_admin'       => 'Super Admin',
                'admin'             => 'Administrator',
                'supplier'          => 'Supplier',
                'factory'           => 'Factory',
                'seller'            => 'Seller',
                'b2b_buyer'         => 'B2B Buyer',
                'warehouse_manager' => 'Warehouse Manager',
                'rider'             => 'Rider',
                'affiliate'         => 'Affiliate',
                'influencer'         => 'Influencer',
                'pickup_point_manager' => 'Pickup Point Manager',
                'franchise'         => 'Franchise',
                'franchise_branch_manager' => 'Franchise Branch Manager',
                'franchise_branch_staff' => 'Franchise Branch Staff',
                'franchise_applicant' => 'Franchise Applicant',
                'distributor'       => 'Distributor',
                'logistics_manager' => 'Logistics Manager',
                'support_agent'     => 'Customer Support',
                'accountant'        => 'Accountant',
                'marketing_manager' => 'Marketing Manager',
                'procurement_manager' => 'Procurement Manager',
                'customer'          => 'Customer',
            ];

            $permissionCodes = [
                'dashboard.view'       => 'dashboard',
                'users.view'           => 'users',
                'users.manage'         => 'users',
                'roles.manage'         => 'access',
                'businesses.view'      => 'businesses',
                'businesses.manage'    => 'businesses',
                'products.view'        => 'products',
                'products.create'      => 'products',
                'products.update'      => 'products',
                'products.approve'     => 'products',
                'orders.view'          => 'orders',
                'orders.manage'        => 'orders',
                'inventory.view'       => 'inventory',
                'inventory.manage'     => 'inventory',
                'shipments.view'       => 'logistics',
                'shipments.manage'     => 'logistics',
                'payments.view'        => 'payments',
                'payments.manage'      => 'payments',
                'wallet.withdraw'      => 'wallet',
                'reports.view'         => 'reports',
                'settings.manage'      => 'settings',
                'audit.view'           => 'audit',
                'rfq.manage'           => 'b2b',
                'deliveries.manage'    => 'deliveries',
                'commissions.view'     => 'commissions',
                'store.manage'         => 'store',
                'people.view'          => 'people',
                'procurement.view'     => 'procurement',
                'support.view'         => 'support',
                'growth.view'          => 'growth',
                'finance.view'         => 'finance',
                'settings.view'        => 'settings',
                'production.view'      => 'production',
                'production.manage'    => 'production',
                'production.approve'   => 'production',
                'procurement.manage'   => 'procurement',
                'procurement.approve'  => 'procurement',
                'territories.view'    => 'territories',
                'territories.manage'  => 'territories',
                'retailers.view'      => 'retailers',
                'retailers.manage'    => 'retailers',
                'retailers.approve'   => 'retailers',
                'sales_targets.view'  => 'sales_targets',
                'sales_targets.manage'=> 'sales_targets',
                'expenses.view'        => 'finance',
                'expenses.manage'      => 'finance',
                'franchise.applications.view' => 'franchise_applications',
                'franchise.branches.view' => 'franchise_branches',
                'franchise.branches.manage' => 'franchise_branches',
                'franchise.inventory.manage' => 'franchise_inventory',
                'franchise.territories.view' => 'franchise_territories',
                'franchise.territories.manage' => 'franchise_territories',
                'franchise.compliance.view' => 'franchise_compliance',
                'franchise.compliance.manage' => 'franchise_compliance',
                'franchise.agreements.view' => 'franchise_agreements',
                'franchise.agreements.accept' => 'franchise_agreements',
                'franchise.royalties.view' => 'franchise_royalties',
                'franchise.royalties.manage' => 'franchise_royalties',
                'franchise.royalties.submit' => 'franchise_royalties',
                'pickup.points.view' => 'pickup',
                'pickup.parcels.manage' => 'pickup',
                'affiliate.links.manage' => 'affiliate',
                'affiliate.campaigns.manage' => 'affiliate',
                'influencer.profile.manage' => 'influencer',
                'influencer.channels.manage' => 'influencer',
            ];

            $roleIds = [];
            $permissionIds = [];

            foreach ($roles as $code => $name) {
                DB::table('roles')->updateOrInsert(
                    ['code' => $code],
                    [
                        'name' => $name,
                        'guard_name' => 'web',
                        'is_system' => true,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );

                $roleIds[$code] = DB::table('roles')
                    ->where('code', $code)->value('id');
            }

            foreach ($permissionCodes as $code => $module) {
                DB::table('permissions')->updateOrInsert(
                    ['code' => $code],
                    [
                        'name' => ucwords(str_replace('.', ' ', $code)),
                        'module' => $module,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );

                $permissionIds[$code] = DB::table('permissions')
                    ->where('code', $code)->value('id');
            }

            $allPermissions = array_keys($permissionIds);

            $rolePermissions = [
                'super_admin' => $allPermissions,

                'admin' => $allPermissions,

                'supplier' => [
                    'dashboard.view', 'products.view', 'products.create',
                    'products.update', 'orders.view', 'orders.manage',
                    'inventory.view', 'inventory.manage', 'shipments.view', 'production.view', 'production.manage', 'payments.view',
                    'reports.view', 'store.manage', 'rfq.manage', 'wallet.withdraw', 'people.view',
                ],

                'factory' => [
                    'dashboard.view', 'products.view', 'products.update',
                    'orders.view', 'orders.manage', 'inventory.view',
                    'inventory.manage', 'shipments.view', 'reports.view', 'people.view', 'production.view', 'production.manage', 'production.approve',
                ],

                'seller' => [
                    'dashboard.view', 'products.view', 'products.create',
                    'products.update', 'orders.view', 'orders.manage',
                    'inventory.view', 'inventory.manage', 'shipments.view', 'payments.view',
                    'reports.view', 'store.manage', 'wallet.withdraw', 'people.view',
                ],

                'b2b_buyer' => [
                    'dashboard.view', 'products.view', 'orders.view',
                    'orders.manage', 'payments.view', 'rfq.manage',
                ],

                'warehouse_manager' => [
                    'dashboard.view', 'inventory.view', 'inventory.manage',
                    'orders.view', 'shipments.view', 'shipments.manage',
                    'reports.view', 'settings.view',
                ],

                'rider' => [
                    'dashboard.view', 'deliveries.manage', 'shipments.view',
                ],

                'affiliate' => [
                    'dashboard.view', 'commissions.view', 'reports.view', 'products.view', 'growth.view', 'people.view',
                    'affiliate.links.manage', 'affiliate.campaigns.manage', 'wallet.withdraw',
                ],

                'influencer' => [
                    'dashboard.view', 'commissions.view', 'reports.view', 'growth.view',
                    'influencer.profile.manage', 'influencer.channels.manage', 'wallet.withdraw',
                ],

                'pickup_point_manager' => [
                    'dashboard.view', 'pickup.points.view', 'pickup.parcels.manage', 'orders.view', 'reports.view',
                ],

                'franchise_applicant' => [
                    'dashboard.view', 'franchise.applications.view',
                ],

                'franchise' => [
                    'dashboard.view', 'businesses.view', 'orders.view',
                    'reports.view', 'people.view', 'inventory.view', 'products.view',
                    'franchise.branches.view', 'franchise.branches.manage',
                    'franchise.royalties.view', 'franchise.royalties.manage',
                    'franchise.royalties.submit', 'franchise.territories.view',
                    'franchise.territories.manage', 'franchise.compliance.view',
                    'franchise.compliance.manage', 'franchise.agreements.view',
                    'franchise.agreements.accept',
                ],

                'franchise_branch_staff' => [
                    'dashboard.view', 'franchise.branches.view', 'inventory.view', 'products.view',
                ],

                'franchise_branch_manager' => [
                    'dashboard.view', 'franchise.branches.view',
                    'franchise.royalties.view', 'franchise.royalties.submit',
                    'franchise.territories.view', 'franchise.compliance.view', 'franchise.agreements.view',
                    'franchise.inventory.manage', 'inventory.view', 'products.view', 'orders.view', 'reports.view',
                ],

                'distributor' => [
                    'dashboard.view', 'businesses.view', 'products.view', 'orders.view',
                    'orders.manage', 'inventory.view', 'inventory.manage', 'shipments.view',
                    'shipments.manage', 'payments.view', 'reports.view', 'people.view', 'procurement.view', 'procurement.manage', 'procurement.approve', 'territories.view', 'territories.manage', 'retailers.view', 'retailers.manage', 'retailers.approve', 'sales_targets.view', 'sales_targets.manage', 'expenses.view', 'expenses.manage',
                ],

                'logistics_manager' => [
                    'dashboard.view', 'shipments.view', 'shipments.manage', 'deliveries.manage',
                    'reports.view', 'people.view',
                ],

                'support_agent' => [
                    'dashboard.view', 'support.view', 'orders.view', 'reports.view',
                ],

                'accountant' => [
                    'dashboard.view', 'finance.view', 'payments.view', 'reports.view',
                ],

                'marketing_manager' => [
                    'dashboard.view', 'growth.view', 'reports.view', 'commissions.view',
                ],

                'procurement_manager' => [
                    'dashboard.view', 'procurement.view', 'rfq.manage', 'inventory.view',
                    'orders.view', 'reports.view',
                ],

                'customer' => [
                    'dashboard.view', 'products.view', 'orders.view', 'people.view',
                ],
            ];

            foreach ($rolePermissions as $roleCode => $codes) {
                foreach ($codes as $code) {
                    DB::table('role_permissions')->insertOrIgnore([
                        'role_id' => $roleIds[$roleCode],
                        'permission_id' => $permissionIds[$code],
                    ]);
                }
            }
        });
    }
}

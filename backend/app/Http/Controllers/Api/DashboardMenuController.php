<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardMenuController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $catalog = config('dashboard');
        $roles = $user->roles()->orderBy('name')->get(['roles.id', 'roles.code', 'roles.name']);
        $roleCodes = $roles->pluck('code')->all();
        $isSuperAdmin = in_array('super_admin', $roleCodes, true);
        $menus = [];

        foreach ($roleCodes as $roleCode) {
            $menuRoleCode = $roleCode;

            foreach ($catalog['menus'][$menuRoleCode] ?? [] as $group) {
                $items = collect($group['items'] ?? [])->filter(function (array $item) use ($user, $isSuperAdmin): bool {
                    if ($isSuperAdmin) {
                        return true;
                    }

                    $path = parse_url($item['href'] ?? '/', PHP_URL_PATH) ?: '/';
                    $segments = array_values(array_filter(explode('/', trim($path, '/'))));
                    $section = $segments[1] ?? null;
                    $moduleBySection = [
                        'products' => 'products', 'categories' => 'products', 'brands' => 'products', 'collections' => 'products',
                        'variants' => 'products', 'pricing' => 'products',
                        'moq' => 'products', 'discounts' => 'products', 'import' => 'products',
                        'stock-alerts' => 'inventory', 'alerts' => 'inventory',
                        'messages' => 'support',
                        'company' => 'people', 'verification' => 'people', 'channels' => 'people', 'appearance' => 'settings',
                        'notifications' => 'settings', 'vehicle' => 'logistics', 'history' => 'logistics',
                        'approvals' => 'products', 'stores' => 'businesses', 'reviews' => 'products',
                        'media' => 'products', 'labels' => 'products', 'catalog' => 'products',
                        'orders' => 'orders', 'fulfilment' => 'orders', 'returns' => 'orders',
                        'tracking' => 'orders', 'inventory' => 'inventory', 'stock' => 'inventory',
                        'warehouses' => 'inventory', 'transfers' => 'inventory', 'receiving' => 'inventory',
                        'putaway' => 'inventory', 'picking' => 'inventory', 'packing' => 'inventory',
                        'batches' => 'inventory', 'finance' => 'finance', 'transactions' => 'finance',
                        'payouts' => 'finance', 'payments' => 'finance', 'commission' => 'finance', 'tax' => 'finance',
                        'invoices' => 'finance', 'earnings' => 'finance', 'wallet' => 'finance',
                        'expenses' => 'finance', 'reconciliation' => 'finance', 'accounts' => 'finance',
                        'payables' => 'finance',
                        'logistics' => 'logistics', 'riders' => 'logistics', 'dispatch' => 'logistics',
                        'shipping' => 'logistics', 'couriers' => 'logistics', 'routes' => 'logistics',
                        'zones' => 'logistics', 'transit' => 'logistics', 'pickups' => 'logistics',
                        'users' => 'people', 'businesses' => 'people', 'staff' => 'people',
                        'territories' => 'territories', 'regions' => 'territories',
                        'retailers' => 'retailers', 'retailer-applications' => 'retailers', 'credit' => 'retailers',
                        'wholesale-orders' => 'orders', 'deliveries' => 'logistics', 'sales-targets' => 'sales_targets',
                        'production' => 'production', 'materials' => 'production', 'work-orders' => 'production', 'quality' => 'production',
                        'finished-goods' => 'inventory', 'wholesale' => 'procurement', 'samples' => 'procurement',
                        'targets' => 'sales_targets',
                        'branches' => 'franchise.branches', 'royalties' => 'franchise.royalties',
                        'applications' => 'franchise.applications',
                        'team' => 'people', 'roles' => 'people', 'permissions' => 'people',
                        'verifications' => 'people', 'profile' => 'people', 'documents' => 'people',
                        'audit' => 'people', 'marketing' => 'growth', 'campaigns' => 'growth', 'tasks' => 'growth', 'links' => 'growth', 'qr' => 'growth', 'codes' => 'growth',
                        'content' => 'growth', 'coupons' => 'growth', 'deals' => 'growth',
                        'ads' => 'growth', 'affiliates' => 'growth', 'creatives' => 'growth',
                        'loyalty' => 'growth', 'analytics' => 'growth', 'reports' => 'reports',
                        'performance' => 'reports', 'traffic' => 'reports', 'conversions' => 'reports',
                        'suppliers' => 'procurement', 'factories' => 'procurement',
                        'requisitions' => 'procurement', 'rfqs' => 'procurement', 'quotations' => 'procurement',
                        'purchases' => 'procurement', 'contracts' => 'procurement', 'sources' => 'procurement',
                        'support' => 'support', 'tickets' => 'support', 'chat' => 'support',
                        'complaints' => 'support', 'disputes' => 'support', 'knowledge' => 'support',
                        'feedback' => 'support', 'settings' => 'settings', 'locations' => 'settings',
                        'localization' => 'settings', 'integrations' => 'settings', 'security' => 'settings',
                        'system' => 'settings',
                    ];
                    $module = $moduleBySection[$section] ?? null;
                    $permission = array_key_exists('permission', $item)
                        ? $item['permission']
                        : ($module ? $module.'.view' : ($section === null ? null : '__unmapped__'));

                    return $permission === null || $user->hasPermissionTo($permission);
                })->values()->all();

                if ($items !== []) {
                    $menus[$roleCode][] = [
                        'label' => $group['label'],
                        'icon' => $group['icon'] ?? 'circle',
                        'items' => $items,
                    ];
                }
            }
        }

        return response()->json([
            'roles' => $roles->map(fn ($role) => [
                'code' => $role->code,
                'name' => $catalog['roles'][$role->code] ?? $role->name,
            ])->values(),
            'menus' => $menus,
            'default_role' => in_array('super_admin', $roleCodes, true)
                ? 'super_admin'
                : ($roleCodes[0] ?? null),
        ]);
    }
}

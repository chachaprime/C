<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PermissionManagementController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'roles' => Role::query()->with('permissions:id,name,code,module,description')
                ->orderBy('name')->get(['id', 'name', 'code', 'description', 'is_system']),
            'permissions' => Permission::query()->orderBy('module')->orderBy('name')
                ->get(['id', 'name', 'code', 'module', 'description']),
        ]);
    }

    public function updateRolePermissions(Request $request, Role $role): JsonResponse
    {
        abort_if($role->code === 'super_admin', 422, 'Super Admin permissions cannot be restricted from this screen.');

        $data = $request->validate([
            'permission_ids' => ['present', 'array'],
            'permission_ids.*' => ['integer', 'distinct', Rule::exists('permissions', 'id')],
        ]);

        $role->permissions()->sync($data['permission_ids']);

        return response()->json([
            'message' => 'Role permissions updated.',
            'role' => $role->fresh()->load('permissions:id,name,code,module,description'),
        ]);
    }
}

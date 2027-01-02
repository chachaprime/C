<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'role' => ['sometimes', 'string', 'max:80'],
            'verification' => ['sometimes', 'in:verified,unverified'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $users = User::query()
            ->with(['roles:id,name,code'])
            ->when($filters['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('name', 'like', "%{$term}%")
                        ->orWhere('email', 'like', "%{$term}%");
                });
            })
            ->when($filters['role'] ?? null, function ($query, string $role): void {
                $query->whereHas('roles', fn ($roles) => $roles->where('code', $role));
            })
            ->when($filters['verification'] ?? null, function ($query, string $verification): void {
                if ($verification === 'verified') {
                    $query->whereNotNull('email_verified_at');
                } else {
                    $query->whereNull('email_verified_at');
                }
            })
            ->orderByDesc('created_at')
            ->paginate($filters['per_page'] ?? 20);

        return response()->json([
            'users' => $users,
            'roles' => \App\Models\Role::query()->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }
}

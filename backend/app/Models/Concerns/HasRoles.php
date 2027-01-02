<?php

namespace App\Models\Concerns;

use App\Models\Business;
use App\Models\Role;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

trait HasRoles
{
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->withPivot('assigned_at');
    }

    public function businesses(): BelongsToMany
    {
        return $this->belongsToMany(
            Business::class,
            'business_members'
        )
            ->withPivot(['role_id', 'status', 'joined_at'])
            ->wherePivot('status', 'active');
    }

    public function hasRole(string|array $roles): bool
    {
        $roles = is_array($roles)
            ? $roles
            : explode(',', $roles);

        $roles = array_map('trim', $roles);

        return $this->roles()
            ->whereIn('code', $roles)
            ->exists();
    }

    public function hasPermissionTo(string $permission): bool
    {
        if ($this->roles()->where('code', 'super_admin')->exists()) {
            return true;
        }

        return $this->roles()
            ->whereHas('permissions', function ($query) use ($permission) {
                $query->where('code', $permission);
            })
            ->exists();
    }

    public function hasBusinessMembership(int $businessId): bool
    {
        if ($this->roles()->where('code', 'super_admin')->exists()) {
            return true;
        }

        return DB::table('business_members')
            ->where('user_id', $this->id)
            ->where('business_id', $businessId)
            ->where('status', 'active')
            ->exists();
    }

    public function hasBusinessRole(
        int $businessId,
        string|array $roles
    ): bool {
        if ($this->roles()->where('code', 'super_admin')->exists()) {
            return true;
        }

        $roles = is_array($roles) ? $roles : explode(',', $roles);

        return DB::table('business_members as bm')
            ->join('roles as r', 'r.id', '=', 'bm.role_id')
            ->where('bm.user_id', $this->id)
            ->where('bm.business_id', $businessId)
            ->where('bm.status', 'active')
            ->whereIn('r.code', $roles)
            ->exists();
    }

    public function hasBusinessPermission(
        int $businessId,
        string $permission
    ): bool {
        if ($this->roles()->where('code', 'super_admin')->exists()) {
            return true;
        }

        return DB::table('business_members as bm')
            ->join('roles as r', 'r.id', '=', 'bm.role_id')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('bm.user_id', $this->id)
            ->where('bm.business_id', $businessId)
            ->where('bm.status', 'active')
            ->where('p.code', $permission)
            ->exists();
    }
}

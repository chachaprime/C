<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Business extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'business_type',
        'official_store_code',
        'status',
        'created_by',
        'settings',
    ];

    protected $appends = ['is_official'];

    public function getIsOfficialAttribute(): bool
    {
        return $this->official_store_code === 'chacha';
    }

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function walletAccounts(): HasMany
    {
        return $this->hasMany(SellerWalletAccount::class);
    }

    public function walletEntries(): HasMany
    {
        return $this->hasMany(SellerWalletEntry::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'business_members'
        )->withPivot([
            'role_id',
            'status',
            'joined_at',
        ]);
    }
}

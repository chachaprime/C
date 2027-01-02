<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SellerWalletAccount extends Model
{
    protected $fillable = ['business_id', 'currency_code', 'status'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function payoutRequests(): HasMany
    {
        return $this->hasMany(SellerPayoutRequest::class, 'wallet_account_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(SellerWalletEntry::class, 'wallet_account_id');
    }
}

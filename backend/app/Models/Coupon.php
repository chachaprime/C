<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coupon extends Model
{
    protected $fillable = ['code','name','discount_type','discount_value','minimum_subtotal','maximum_discount','currency_code','country_id','usage_limit','usage_limit_per_user','usage_count','starts_at','ends_at','is_active'];

    protected function casts(): array
    {
        return ['discount_value'=>'decimal:2','minimum_subtotal'=>'decimal:2','maximum_discount'=>'decimal:2','starts_at'=>'datetime','ends_at'=>'datetime','is_active'=>'boolean'];
    }

    public function redemptions(): HasMany { return $this->hasMany(CouponRedemption::class); }
}

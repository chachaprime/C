<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoyaltySetting extends Model
{
    protected $fillable = ['points_per_currency_unit','points_value_per_currency_unit','maximum_redemption_percent','is_active'];
    protected function casts(): array { return ['points_per_currency_unit'=>'integer','points_value_per_currency_unit'=>'integer','maximum_redemption_percent'=>'integer','is_active'=>'boolean']; }
}

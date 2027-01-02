<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderIncentiveRule extends Model
{
    protected $fillable = [
        'name', 'period_type', 'delivery_type', 'currency_code', 'min_deliveries',
        'min_success_rate_basis_points', 'min_rating_count', 'min_average_rating_tenths',
        'bonus_amount_minor', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'min_deliveries' => 'integer',
            'min_success_rate_basis_points' => 'integer',
            'min_rating_count' => 'integer',
            'min_average_rating_tenths' => 'integer',
            'bonus_amount_minor' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}

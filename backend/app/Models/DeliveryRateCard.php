<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryRateCard extends Model
{
    protected $fillable = [
        'country_id', 'city_id', 'currency_code', 'base_fee', 'per_km_fee',
        'minimum_fee', 'maximum_fee', 'free_shipping_over', 'included_km', 'is_active',
        'origin_latitude', 'origin_longitude',
    ];

    protected function casts(): array
    {
        return [
            'base_fee' => 'decimal:2',
            'per_km_fee' => 'decimal:2',
            'minimum_fee' => 'decimal:2',
            'maximum_fee' => 'decimal:2',
            'free_shipping_over' => 'decimal:2',
            'included_km' => 'decimal:2',
            'is_active' => 'boolean',
            'origin_latitude' => 'float',
            'origin_longitude' => 'float',
        ];
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }
}

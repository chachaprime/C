<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class City extends Model
{
    protected $fillable = ['country_id', 'name', 'slug', 'region', 'geoname_id', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function deliveryRateCards(): HasMany
    {
        return $this->hasMany(DeliveryRateCard::class);
    }

    public function riderProfiles(): BelongsToMany
    {
        return $this->belongsToMany(RiderProfile::class, 'rider_city_coverage')->withTimestamps();
    }
}

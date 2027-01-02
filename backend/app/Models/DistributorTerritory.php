<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DistributorTerritory extends Model
{
    protected $fillable = ['business_id', 'country_id', 'city_id', 'territory_name', 'area_description', 'postal_codes', 'status', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['postal_codes' => 'array'];
    }

    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
    public function country(): BelongsTo { return $this->belongsTo(Country::class); }
    public function city(): BelongsTo { return $this->belongsTo(City::class); }
    public function retailers(): HasMany { return $this->hasMany(DistributorRetailer::class, 'territory_id'); }
}

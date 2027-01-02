<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class RiderProfile extends Model
{
    protected $fillable = [
        'user_id', 'phone', 'vehicle_type', 'vehicle_registration',
        'approval_status', 'availability_status', 'approved_by', 'approved_at',
        'latitude', 'longitude', 'location_updated_at', 'location_sharing_enabled',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'location_updated_at' => 'datetime',
            'location_sharing_enabled' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cities(): BelongsToMany
    {
        return $this->belongsToMany(City::class, 'rider_city_coverage')
            ->withTimestamps();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}

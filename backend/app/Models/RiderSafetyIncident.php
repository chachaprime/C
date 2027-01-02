<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderSafetyIncident extends Model
{
    protected $fillable = [
        'rider_id', 'acknowledged_by', 'resolved_by', 'incident_type', 'severity',
        'status', 'description', 'latitude', 'longitude', 'reported_at',
        'acknowledged_at', 'resolved_at', 'resolution_note',
    ];

    protected function casts(): array
    {
        return [
            'reported_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}

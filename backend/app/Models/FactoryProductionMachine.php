<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FactoryProductionMachine extends Model
{
    protected $fillable = [
        'business_id', 'machine_code', 'name', 'machine_type', 'capacity_per_hour',
        'capacity_unit', 'available_hours_per_day', 'status', 'last_maintenance_at',
        'next_maintenance_at', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'capacity_per_hour' => 'decimal:2',
            'available_hours_per_day' => 'decimal:2',
            'last_maintenance_at' => 'date',
            'next_maintenance_at' => 'date',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ProductionWorkOrderMachineAssignment::class, 'machine_id');
    }
}

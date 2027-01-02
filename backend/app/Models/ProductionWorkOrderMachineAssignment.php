<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionWorkOrderMachineAssignment extends Model
{
    protected $fillable = [
        'business_id', 'work_order_id', 'machine_id', 'scheduled_start_at',
        'scheduled_end_at', 'planned_hours', 'actual_hours', 'assigned_by', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_start_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
            'planned_hours' => 'decimal:2',
            'actual_hours' => 'decimal:2',
        ];
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(FactoryProductionMachine::class, 'machine_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionWorkOrder::class, 'work_order_id');
    }
}

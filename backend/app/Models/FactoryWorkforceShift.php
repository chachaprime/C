<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryWorkforceShift extends Model
{
    protected $fillable = [
        'business_id', 'workforce_member_id', 'work_order_id', 'shift_name',
        'starts_at', 'ends_at', 'break_minutes', 'status', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'break_minutes' => 'integer',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(FactoryWorkforceMember::class, 'workforce_member_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionWorkOrder::class, 'work_order_id');
    }
}

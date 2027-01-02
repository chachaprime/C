<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class WarehouseSerialEvent extends Model
{
    protected $fillable = [
        'serial_unit_id', 'business_id', 'actor_id', 'warehouse_movement_id',
        'event_type', 'from_warehouse_id', 'to_warehouse_id', 'reference', 'metadata',
    ];

    protected function casts(): array { return ['metadata' => 'array']; }
    public function serial(): BelongsTo { return $this->belongsTo(WarehouseSerialUnit::class, 'serial_unit_id'); }
    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_id'); }
}

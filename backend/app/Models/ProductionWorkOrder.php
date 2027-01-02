<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionWorkOrder extends Model
{
    protected $fillable = [
        'business_id', 'product_id', 'work_order_number', 'planned_quantity', 'completed_quantity', 'warehouse_received_quantity',
        'status', 'planned_start_at', 'planned_finish_at', 'production_notes', 'quality_status',
        'quality_notes', 'created_by', 'updated_by', 'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return ['planned_quantity' => 'integer', 'completed_quantity' => 'integer', 'warehouse_received_quantity' => 'integer', 'planned_start_at' => 'date', 'planned_finish_at' => 'date', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(ProductionWorkOrderMaterial::class, 'work_order_id');
    }

    public function costs(): HasMany
    {
        return $this->hasMany(ProductionWorkOrderCost::class, 'work_order_id');
    }

    public function machineAssignments(): HasMany
    {
        return $this->hasMany(ProductionWorkOrderMachineAssignment::class, 'work_order_id');
    }

    public function workforceShifts(): HasMany
    {
        return $this->hasMany(FactoryWorkforceShift::class, 'work_order_id');
    }

    public function qualityInspections(): HasMany
    {
        return $this->hasMany(FactoryQualityInspection::class, 'work_order_id');
    }

    public function productionBatches(): HasMany
    {
        return $this->hasMany(FactoryProductionBatch::class, 'work_order_id');
    }
}

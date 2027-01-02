<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionMaterialMovement extends Model
{
    protected $fillable = [
        'business_id', 'production_material_id', 'work_order_id', 'user_id', 'movement_type',
        'quantity_change', 'quantity_before', 'quantity_after', 'reference', 'notes',
    ];

    protected function casts(): array
    {
        return ['quantity_change' => 'integer', 'quantity_before' => 'integer', 'quantity_after' => 'integer'];
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(ProductionMaterial::class, 'production_material_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionWorkOrder::class, 'work_order_id');
    }
}

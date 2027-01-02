<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FactoryQualityInspection extends Model
{
    protected $fillable = ['business_id', 'work_order_id', 'inspector_id', 'inspected_at', 'inspection_stage', 'result', 'sample_quantity', 'notes'];

    protected function casts(): array
    {
        return ['inspected_at' => 'date', 'sample_quantity' => 'integer'];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionWorkOrder::class, 'work_order_id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }

    public function defects(): HasMany
    {
        return $this->hasMany(FactoryQualityDefect::class, 'inspection_id');
    }
}

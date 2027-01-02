<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryProductionBatch extends Model
{
    protected $fillable = ['business_id', 'work_order_id', 'batch_code', 'quantity', 'manufactured_at', 'status', 'material_traceability', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'manufactured_at' => 'date', 'material_traceability' => 'array'];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionWorkOrder::class, 'work_order_id');
    }

    public function certificate(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(FactoryQualityCertificate::class, 'batch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

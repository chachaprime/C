<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionWorkOrderMaterial extends Model
{
    protected $fillable = ['work_order_id', 'production_material_id', 'required_quantity', 'issued_quantity'];

    protected function casts(): array
    {
        return ['required_quantity' => 'integer', 'issued_quantity' => 'integer'];
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(ProductionMaterial::class, 'production_material_id');
    }
}

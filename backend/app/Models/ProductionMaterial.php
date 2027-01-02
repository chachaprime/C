<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionMaterial extends Model
{
    protected $fillable = ['business_id', 'material_code', 'name', 'unit', 'reorder_level', 'on_hand_quantity', 'status'];

    protected function casts(): array
    {
        return ['reorder_level' => 'integer', 'on_hand_quantity' => 'integer'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}

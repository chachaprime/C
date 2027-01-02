<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseLocation extends Model
{
    protected $fillable = ['business_id', 'warehouse_id', 'code', 'zone', 'aisle', 'rack', 'shelf', 'bin', 'capacity_units', 'is_active'];

    protected function casts(): array
    {
        return ['capacity_units' => 'integer', 'is_active' => 'boolean'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(WarehouseStockBatch::class, 'warehouse_location_id');
    }
}

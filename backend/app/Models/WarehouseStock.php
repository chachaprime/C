<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseStock extends Model
{
    protected $fillable = ['warehouse_id', 'product_id', 'quantity', 'reorder_level'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'reorder_level' => 'integer'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(WarehouseStockBatch::class, 'warehouse_id', 'warehouse_id')
            ->whereColumn('product_id', 'warehouse_stocks.product_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

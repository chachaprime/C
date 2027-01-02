<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseVariantStock extends Model
{
    protected $fillable = ['warehouse_id', 'product_id', 'product_variant_id', 'quantity', 'reorder_level'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'reorder_level' => 'integer'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(WarehouseStockBatch::class, 'product_variant_id', 'product_variant_id')
            ->whereColumn('warehouse_stock_batches.warehouse_id', 'warehouse_variant_stocks.warehouse_id');
    }
}

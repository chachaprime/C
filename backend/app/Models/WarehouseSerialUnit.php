<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;

class WarehouseSerialUnit extends Model
{
    protected $fillable = [
        'business_id', 'product_id', 'product_variant_id', 'warehouse_id',
        'warehouse_stock_batch_id', 'serial_number', 'status', 'last_movement_id',
        'received_at', 'dispatched_at',
    ];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'dispatched_at' => 'datetime'];
    }

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'product_variant_id'); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function batch(): BelongsTo { return $this->belongsTo(WarehouseStockBatch::class, 'warehouse_stock_batch_id'); }
    public function events(): HasMany { return $this->hasMany(WarehouseSerialEvent::class, 'serial_unit_id')->orderBy('id'); }
}

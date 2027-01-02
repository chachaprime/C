<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseStockAuditItem extends Model
{
    protected $fillable = ['audit_id', 'product_id', 'product_variant_id', 'inventory_key', 'system_quantity', 'counted_quantity', 'counted_by', 'counted_at'];

    protected function casts(): array
    {
        return ['system_quantity' => 'integer', 'counted_quantity' => 'integer', 'counted_at' => 'datetime'];
    }

    public function audit(): BelongsTo
    {
        return $this->belongsTo(WarehouseStockAudit::class, 'audit_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

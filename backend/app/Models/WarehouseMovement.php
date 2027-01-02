<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseMovement extends Model
{
    protected $fillable = [
        'business_id', 'warehouse_id', 'product_id', 'product_variant_id', 'user_id', 'movement_type',
        'quantity_change', 'quantity_before', 'quantity_after', 'reference', 'notes',
    ];

    protected function casts(): array
    {
        return ['quantity_change' => 'integer', 'quantity_before' => 'integer', 'quantity_after' => 'integer'];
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

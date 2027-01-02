<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id', 'product_id', 'product_variant_id', 'business_id', 'franchise_branch_id', 'fulfillment_warehouse_id', 'product_name', 'product_sku', 'quantity',
        'unit_price', 'line_total', 'product_snapshot', 'fulfillment_status', 'fulfilled_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'product_snapshot' => 'array',
            'fulfilled_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function franchiseBranch(): BelongsTo
    {
        return $this->belongsTo(FranchiseBranch::class, 'franchise_branch_id');
    }

    public function fulfillmentWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'fulfillment_warehouse_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DistributorSalesOrderItem extends Model
{
    protected $fillable = ['sales_order_id', 'product_id', 'product_name', 'sku', 'quantity', 'unit_price_minor', 'line_total_minor'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_price_minor' => 'integer', 'line_total_minor' => 'integer'];
    }

    public function order(): BelongsTo { return $this->belongsTo(DistributorSalesOrder::class, 'sales_order_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}

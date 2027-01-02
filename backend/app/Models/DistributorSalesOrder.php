<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DistributorSalesOrder extends Model
{
    protected $fillable = ['distributor_business_id', 'retailer_link_id', 'warehouse_id', 'order_number', 'currency_code', 'payment_type', 'payment_status', 'status', 'subtotal_minor', 'total_minor', 'retailer_note', 'internal_note', 'created_by', 'approved_by', 'approved_at', 'dispatched_by', 'dispatched_at'];

    protected function casts(): array
    {
        return ['subtotal_minor' => 'integer', 'total_minor' => 'integer', 'approved_at' => 'immutable_datetime', 'dispatched_at' => 'immutable_datetime'];
    }

    public function distributor(): BelongsTo { return $this->belongsTo(Business::class, 'distributor_business_id'); }
    public function retailerLink(): BelongsTo { return $this->belongsTo(DistributorRetailer::class, 'retailer_link_id'); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function items(): HasMany { return $this->hasMany(DistributorSalesOrderItem::class, 'sales_order_id'); }
    public function delivery(): HasOne { return $this->hasOne(DistributorSalesDelivery::class, 'sales_order_id'); }
}

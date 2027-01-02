<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseTransfer extends Model
{
    protected $fillable = [
        'business_id', 'from_warehouse_id', 'to_warehouse_id', 'product_id', 'product_variant_id',
        'requested_by', 'reviewed_by', 'quantity', 'status', 'reference',
        'notes', 'review_notes', 'reviewed_at', 'completed_at', 'logistics_status', 'dispatch_reference', 'dispatched_at', 'received_at', 'received_by', 'recipient_name', 'received_quantity', 'proof_photo_path', 'receiving_note', 'discrepancy_note', 'discrepancy_resolution_note', 'discrepancy_resolved_by', 'discrepancy_resolved_at',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'received_quantity' => 'integer', 'reviewed_at' => 'datetime', 'completed_at' => 'datetime', 'dispatched_at' => 'datetime', 'received_at' => 'datetime'];
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function events()
    {
        return $this->hasMany(WarehouseTransferEvent::class, 'warehouse_transfer_id')->with('actor:id,name')->orderBy('created_at')->orderBy('id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function discrepancyResolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discrepancy_resolved_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}

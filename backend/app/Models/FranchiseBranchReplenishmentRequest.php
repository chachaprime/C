<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FranchiseBranchReplenishmentRequest extends Model
{
    protected $fillable = [
        'branch_id', 'product_id', 'product_variant_id', 'quantity', 'reason',
        'status', 'requested_by', 'reviewed_by', 'warehouse_transfer_id',
        'review_notes', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(FranchiseBranch::class, 'branch_id');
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

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function warehouseTransfer(): BelongsTo
    {
        return $this->belongsTo(WarehouseTransfer::class);
    }
}

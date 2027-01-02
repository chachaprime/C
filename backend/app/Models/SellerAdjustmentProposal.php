<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SellerAdjustmentProposal extends Model
{
    protected $fillable = [
        'business_id', 'adjustment_type', 'direction', 'amount', 'currency_code',
        'reference', 'reason', 'status', 'created_by',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'reviewed_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SellerAdjustmentProposalEvent::class, 'proposal_id')
            ->orderBy('created_at')->orderBy('id');
    }
}

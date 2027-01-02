<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DistributorRetailer extends Model
{
    protected $fillable = ['distributor_business_id', 'retailer_business_id', 'territory_id', 'status', 'credit_limit_minor', 'credit_used_minor', 'credit_reserved_minor', 'credit_currency', 'payment_terms', 'contact_name', 'phone', 'notes', 'review_note', 'created_by', 'reviewed_by', 'reviewed_at'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'immutable_datetime'];
    }

    public function distributor(): BelongsTo { return $this->belongsTo(Business::class, 'distributor_business_id'); }
    public function retailer(): BelongsTo { return $this->belongsTo(Business::class, 'retailer_business_id'); }
    public function territory(): BelongsTo { return $this->belongsTo(DistributorTerritory::class, 'territory_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}

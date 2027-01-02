<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DistributorSalesTarget extends Model
{
    protected $fillable = ['distributor_business_id', 'territory_id', 'retailer_link_id', 'target_name', 'period_type', 'starts_on', 'ends_on', 'currency_code', 'revenue_target_minor', 'orders_target', 'status', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'revenue_target_minor' => 'integer', 'orders_target' => 'integer'];
    }

    public function distributor(): BelongsTo { return $this->belongsTo(Business::class, 'distributor_business_id'); }
    public function territory(): BelongsTo { return $this->belongsTo(DistributorTerritory::class, 'territory_id'); }
    public function retailerLink(): BelongsTo { return $this->belongsTo(DistributorRetailer::class, 'retailer_link_id'); }
}

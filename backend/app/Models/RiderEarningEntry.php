<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderEarningEntry extends Model
{
    protected $fillable = [
        'rider_id', 'delivery_assignment_id', 'distributor_sales_delivery_id',
        'delivery_type', 'entry_type', 'status', 'amount_minor', 'currency_code',
        'reference', 'description', 'earned_at',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'earned_at' => 'immutable_datetime'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function deliveryAssignment(): BelongsTo { return $this->belongsTo(DeliveryAssignment::class); }
    public function distributorDelivery(): BelongsTo { return $this->belongsTo(DistributorSalesDelivery::class, 'distributor_sales_delivery_id'); }
}

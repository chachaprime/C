<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DistributorSalesDelivery extends Model
{
    protected $fillable = ['distributor_business_id', 'sales_order_id', 'city_id', 'rider_id', 'assigned_by', 'tracking_code', 'status', 'assigned_at', 'picked_up_at', 'in_transit_at', 'delivered_at', 'failed_at', 'delivery_note', 'proof_note', 'recipient_name', 'recipient_phone', 'proof_photo_path', 'recipient_signature_path', 'proof_latitude', 'proof_longitude', 'proof_submitted_at'];

    protected function casts(): array
    {
        return ['assigned_at' => 'immutable_datetime', 'picked_up_at' => 'immutable_datetime', 'in_transit_at' => 'immutable_datetime', 'delivered_at' => 'immutable_datetime', 'failed_at' => 'immutable_datetime', 'proof_submitted_at' => 'immutable_datetime'];
    }

    public function distributor(): BelongsTo { return $this->belongsTo(Business::class, 'distributor_business_id'); }
    public function order(): BelongsTo { return $this->belongsTo(DistributorSalesOrder::class, 'sales_order_id'); }
    public function city(): BelongsTo { return $this->belongsTo(City::class); }
    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function events(): HasMany { return $this->hasMany(DistributorSalesDeliveryEvent::class, 'delivery_id'); }
}

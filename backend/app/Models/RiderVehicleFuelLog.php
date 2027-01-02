<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderVehicleFuelLog extends Model
{
    protected $fillable = ['vehicle_id','rider_id','filled_on','odometer_km','quantity_litres','amount_minor','currency','station','receipt_reference','status'];
    protected function casts(): array { return ['filled_on'=>'date','odometer_km'=>'integer','quantity_litres'=>'decimal:3','amount_minor'=>'integer']; }
    public function vehicle(): BelongsTo { return $this->belongsTo(RiderVehicle::class, 'vehicle_id'); }
    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
}

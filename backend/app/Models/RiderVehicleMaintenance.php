<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderVehicleMaintenance extends Model
{
    protected $table = 'rider_vehicle_maintenance';
    protected $fillable = ['vehicle_id','rider_id','maintenance_type','description','service_date','odometer_km','cost_minor','currency','status','admin_note','reviewed_by','reviewed_at'];
    protected function casts(): array { return ['service_date'=>'date','odometer_km'=>'integer','cost_minor'=>'integer','reviewed_at'=>'datetime']; }
    public function vehicle(): BelongsTo { return $this->belongsTo(RiderVehicle::class, 'vehicle_id'); }
    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RiderVehicle extends Model
{
    protected $fillable = ['rider_id','vehicle_type','make','model','registration_number','ownership_type','model_year','odometer_km','status','next_service_due_on','next_service_odometer_km','notes','created_by'];

    protected function casts(): array
    {
        return ['model_year'=>'integer','odometer_km'=>'integer','next_service_due_on'=>'date','next_service_odometer_km'=>'integer'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function maintenanceRecords(): HasMany { return $this->hasMany(RiderVehicleMaintenance::class, 'vehicle_id'); }
    public function fuelLogs(): HasMany { return $this->hasMany(RiderVehicleFuelLog::class, 'vehicle_id'); }
}

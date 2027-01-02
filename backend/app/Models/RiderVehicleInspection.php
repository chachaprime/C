<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderVehicleInspection extends Model
{
    protected $table = 'rider_vehicle_inspections';

    protected $fillable = ['rider_id', 'inspected_on', 'odometer_reading', 'checklist', 'rider_notes', 'status', 'next_due_on', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected function casts(): array
    {
        return ['inspected_on' => 'date', 'next_due_on' => 'date', 'checklist' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }

}

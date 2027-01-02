<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryWorkforceAttendance extends Model
{
    protected $table = 'factory_workforce_attendance';
    protected $fillable = ['business_id', 'workforce_member_id', 'attendance_date', 'check_in_at', 'check_out_at', 'status', 'notes', 'recorded_by'];

    protected function casts(): array
    {
        return ['attendance_date' => 'date', 'check_in_at' => 'datetime', 'check_out_at' => 'datetime'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(FactoryWorkforceMember::class, 'workforce_member_id');
    }
}

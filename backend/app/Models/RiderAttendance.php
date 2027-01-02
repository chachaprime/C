<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['rider_id', 'shift_id', 'checked_in_at', 'checked_out_at', 'worked_minutes', 'status', 'late_minutes', 'rider_note', 'exception_code', 'exception_note'])]
class RiderAttendance extends Model
{
    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime', 'checked_out_at' => 'datetime', 'worked_minutes' => 'integer', 'late_minutes' => 'integer'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function shift(): BelongsTo { return $this->belongsTo(RiderShift::class, 'shift_id'); }
}

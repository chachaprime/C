<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FranchiseBranchAttendance extends Model
{
    protected $fillable = [
        'shift_id', 'branch_id', 'staff_id', 'checked_in_at', 'checked_out_at',
        'status', 'late_minutes', 'worked_minutes', 'exception_code', 'staff_note',
    ];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'late_minutes' => 'integer',
            'worked_minutes' => 'integer',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(FranchiseBranchShift::class, 'shift_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(FranchiseBranch::class, 'branch_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(FranchiseBranchStaff::class, 'staff_id');
    }
}

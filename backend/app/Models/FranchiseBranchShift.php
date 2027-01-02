<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FranchiseBranchShift extends Model
{
    protected $fillable = [
        'branch_id', 'staff_id', 'title', 'starts_at', 'ends_at',
        'timezone', 'grace_minutes', 'status', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'grace_minutes' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(FranchiseBranch::class, 'branch_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(FranchiseBranchStaff::class, 'staff_id');
    }

    public function attendance(): HasOne
    {
        return $this->hasOne(FranchiseBranchAttendance::class, 'shift_id');
    }
}

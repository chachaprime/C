<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['rider_id', 'template_id', 'title', 'starts_at', 'ends_at', 'timezone', 'grace_minutes', 'status', 'notes', 'created_by'])]
class RiderShift extends Model
{
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'grace_minutes' => 'integer'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function attendance(): HasOne { return $this->hasOne(RiderAttendance::class, 'shift_id'); }
}

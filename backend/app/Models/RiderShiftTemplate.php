<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['rider_id', 'title', 'weekday', 'starts_at_local', 'duration_minutes', 'timezone', 'grace_minutes', 'effective_from', 'effective_until', 'is_active', 'notes', 'created_by'])]
class RiderShiftTemplate extends Model
{
    protected function casts(): array
    {
        return ['weekday' => 'integer', 'duration_minutes' => 'integer', 'grace_minutes' => 'integer', 'effective_from' => 'date', 'effective_until' => 'date', 'is_active' => 'boolean'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function shifts(): HasMany { return $this->hasMany(RiderShift::class, 'template_id'); }
}

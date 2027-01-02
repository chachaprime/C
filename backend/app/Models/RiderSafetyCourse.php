<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderSafetyCourse extends Model
{
    protected $table = 'rider_safety_courses';

    protected $fillable = ['title', 'description', 'validity_days', 'is_required', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['is_required' => 'boolean', 'is_active' => 'boolean'];
    }

    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

}

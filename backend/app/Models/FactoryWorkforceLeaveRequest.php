<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryWorkforceLeaveRequest extends Model
{
    protected $fillable = ['business_id', 'workforce_member_id', 'leave_type', 'starts_on', 'ends_on', 'reason', 'status', 'reviewed_by', 'reviewed_at', 'review_notes'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'reviewed_at' => 'datetime'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(FactoryWorkforceMember::class, 'workforce_member_id');
    }
}

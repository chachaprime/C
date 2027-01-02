<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderTrainingRecord extends Model
{
    protected $table = 'rider_training_records';

    protected $fillable = ['rider_id', 'course_id', 'completed_on', 'evidence_reference', 'status', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected function casts(): array
    {
        return ['completed_on' => 'date', 'reviewed_at' => 'datetime'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function course(): BelongsTo { return $this->belongsTo(RiderSafetyCourse::class, 'course_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }

}

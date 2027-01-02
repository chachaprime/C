<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderInsurancePolicy extends Model
{
    protected $table = 'rider_insurance_policies';

    protected $fillable = ['rider_id', 'insurer', 'policy_number', 'coverage_description', 'document_reference', 'starts_on', 'expires_on', 'status', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'expires_on' => 'date', 'reviewed_at' => 'datetime'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }

}

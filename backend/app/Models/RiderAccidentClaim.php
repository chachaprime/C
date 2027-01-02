<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderAccidentClaim extends Model
{
    protected $table = 'rider_accident_claims';

    protected $fillable = ['rider_id', 'incident_id', 'claim_type', 'incident_date', 'description', 'claimed_amount_minor', 'currency', 'status', 'claim_reference', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected function casts(): array
    {
        return ['incident_date' => 'date', 'reviewed_at' => 'datetime'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function incident(): BelongsTo { return $this->belongsTo(RiderSafetyIncident::class, 'incident_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }

}

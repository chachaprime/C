<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RiderPayoutMethod extends Model
{
    protected $hidden = ['destination_reference'];

    protected $fillable = [
        'rider_id', 'currency_code', 'method', 'beneficiary_name',
        'destination_reference', 'destination_hint', 'status',
        'verified_by', 'verified_at', 'review_note',
    ];

    protected function casts(): array
    {
        return ['destination_reference' => 'encrypted', 'verified_at' => 'immutable_datetime'];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function verifier(): BelongsTo { return $this->belongsTo(User::class, 'verified_by'); }
    public function payoutRequests(): HasMany { return $this->hasMany(RiderPayoutRequest::class, 'payout_method_id'); }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RiderPayoutRequest extends Model
{
    protected $hidden = ['destination_snapshot'];

    protected $fillable = [
        'payout_number', 'rider_id', 'payout_method_id', 'amount_minor',
        'currency_code', 'status', 'idempotency_key', 'method_snapshot',
        'destination_snapshot', 'destination_hint', 'reason', 'review_note',
        'reviewed_by', 'paid_by', 'transfer_reference', 'requested_at',
        'reviewed_at', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'destination_snapshot' => 'encrypted',
            'requested_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function payoutMethod(): BelongsTo { return $this->belongsTo(RiderPayoutMethod::class, 'payout_method_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function payer(): BelongsTo { return $this->belongsTo(User::class, 'paid_by'); }
    public function events(): HasMany { return $this->hasMany(RiderPayoutEvent::class, 'payout_request_id')->orderBy('created_at'); }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellerPayoutRequestEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'payout_request_id', 'actor_id', 'event_type', 'from_status',
        'to_status', 'note', 'metadata', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function payoutRequest(): BelongsTo
    {
        return $this->belongsTo(SellerPayoutRequest::class, 'payout_request_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

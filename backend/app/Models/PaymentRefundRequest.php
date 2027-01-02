<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefundRequest extends Model
{
    protected $fillable = [
        'refund_number',
        'order_id',
        'payment_attempt_id',
        'requested_by',
        'amount_minor',
        'currency_code',
        'status',
        'idempotency_key',
        'provider_refund_reference',
        'reason_code',
        'reason',
        'failure_code',
        'requested_at',
        'processed_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'requested_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function paymentAttempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}

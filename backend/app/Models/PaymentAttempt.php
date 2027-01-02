<?php

namespace App\Models;

use App\Data\Payments\PaymentAttemptStatus;
use App\Data\Payments\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentAttempt extends Model
{
    protected $fillable = [
        'order_id',
        'provider_code',
        'merchant_account_ref',
        'environment',
        'idempotency_key',
        'provider_reference',
        'amount_minor',
        'currency_code',
        'status',
        'checkout_url',
        'expires_at',
        'provider_updated_at',
        'completed_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'status' => PaymentAttemptStatus::class,
            'expires_at' => 'immutable_datetime',
            'provider_updated_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefundRequest::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}

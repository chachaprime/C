<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderSettlementRow extends Model
{
    protected $fillable = [
        'batch_id', 'payment_attempt_id', 'provider_reference', 'settlement_reference',
        'gross_amount_minor', 'fee_amount_minor', 'net_amount_minor', 'currency_code',
        'settled_at', 'reconciliation_status', 'issues',
    ];

    protected function casts(): array
    {
        return [
            'gross_amount_minor' => 'integer', 'fee_amount_minor' => 'integer',
            'net_amount_minor' => 'integer', 'settled_at' => 'immutable_datetime',
            'issues' => 'array',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProviderSettlementBatch::class, 'batch_id');
    }

    public function paymentAttempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class);
    }
}

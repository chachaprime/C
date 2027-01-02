<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentLedgerJournal extends Model
{
    protected $fillable = [
        'journal_number',
        'source_type',
        'source_id',
        'order_id',
        'payment_attempt_id',
        'provider_code',
        'merchant_account_ref',
        'provider_reference',
        'currency_code',
        'effective_at',
        'recorded_at',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'effective_at' => 'immutable_datetime',
            'recorded_at' => 'immutable_datetime',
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

    public function postings(): HasMany
    {
        return $this->hasMany(PaymentLedgerPosting::class, 'journal_id');
    }
}

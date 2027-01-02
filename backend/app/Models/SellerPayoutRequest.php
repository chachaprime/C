<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SellerPayoutRequest extends Model
{
    protected $hidden = ['destination_reference'];

    protected $fillable = [
        'payout_number', 'wallet_account_id', 'business_id', 'requested_by',
        'reviewed_by', 'amount_minor', 'currency_code', 'status',
        'idempotency_key', 'payout_method', 'destination_reference',
        'provider_reference', 'provider_code', 'merchant_account_ref', 'provider_environment', 'failure_code', 'reason', 'review_note',
        'requested_at', 'reviewed_at', 'processed_at', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'requested_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'metadata' => 'array',
            'destination_reference' => 'encrypted',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(SellerPayoutRequestEvent::class, 'payout_request_id')->orderBy('created_at');
    }

    public function walletAccount(): BelongsTo
    {
        return $this->belongsTo(SellerWalletAccount::class, 'wallet_account_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}

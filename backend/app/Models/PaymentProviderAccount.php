<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentProviderAccount extends Model
{
    protected $fillable = [
        'provider_code', 'display_name', 'country_code', 'environment',
        'merchant_account_ref', 'settlement_currency', 'presentment_currencies',
        'onboarding_status', 'evidence_note', 'reviewed_by', 'reviewed_at', 'is_enabled',
    ];

    protected function casts(): array
    {
        return [
            'presentment_currencies' => 'array',
            'reviewed_at' => 'immutable_datetime',
            'is_enabled' => 'boolean',
        ];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}

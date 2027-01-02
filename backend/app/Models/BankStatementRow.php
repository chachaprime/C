<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankStatementRow extends Model
{
    protected $fillable = [
        'batch_id', 'provider_settlement_batch_id', 'bank_transaction_reference',
        'settlement_reference', 'credit_amount_minor', 'currency_code',
        'value_date', 'reconciliation_status', 'issues',
    ];

    protected function casts(): array
    {
        return [
            'credit_amount_minor' => 'integer',
            'value_date' => 'immutable_datetime',
            'issues' => 'array',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(BankStatementBatch::class, 'batch_id');
    }

    public function providerSettlementBatch(): BelongsTo
    {
        return $this->belongsTo(ProviderSettlementBatch::class, 'provider_settlement_batch_id');
    }
}

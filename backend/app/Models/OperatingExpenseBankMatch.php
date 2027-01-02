<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OperatingExpenseBankMatch extends Model
{
    protected $fillable = [
        'bank_account_ref', 'bank_transaction_reference', 'statement_file_sha256',
        'expense_id', 'debit_amount_minor', 'currency_code', 'value_date',
        'match_status', 'issues', 'recorded_by', 'matched_at',
    ];

    protected function casts(): array
    {
        return [
            'debit_amount_minor' => 'integer',
            'value_date' => 'immutable_date',
            'issues' => 'array',
            'matched_at' => 'immutable_datetime',
        ];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(OperatingExpense::class, 'expense_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

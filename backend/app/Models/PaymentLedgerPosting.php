<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentLedgerPosting extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'journal_id',
        'account_code',
        'direction',
        'amount_minor',
        'currency_code',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(PaymentLedgerJournal::class, 'journal_id');
    }
}

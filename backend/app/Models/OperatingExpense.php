<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OperatingExpense extends Model
{
    protected $fillable = [
        'business_id', 'category', 'description', 'vendor_name', 'amount_minor', 'currency_code',
        'reference', 'source_type', 'source_id', 'status', 'expense_date', 'paid_at', 'payment_reference',
        'evidence_note', 'created_by', 'reviewed_by', 'reviewed_at', 'paid_recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'source_id' => 'integer',
            'expense_date' => 'date',
            'paid_at' => 'date',
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function events(): HasMany { return $this->hasMany(OperatingExpenseEvent::class, 'expense_id'); }
}

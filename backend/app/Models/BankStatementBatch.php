<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankStatementBatch extends Model
{
    protected $fillable = [
        'bank_name', 'bank_account_ref', 'currency_code', 'original_filename',
        'file_sha256', 'uploaded_by', 'row_count', 'matched_count', 'review_count',
    ];

    protected function casts(): array
    {
        return ['row_count' => 'integer', 'matched_count' => 'integer', 'review_count' => 'integer'];
    }

    public function rows(): HasMany
    {
        return $this->hasMany(BankStatementRow::class, 'batch_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}

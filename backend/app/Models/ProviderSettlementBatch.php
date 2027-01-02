<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProviderSettlementBatch extends Model
{
    protected $fillable = [
        'provider_code', 'merchant_account_ref', 'environment', 'currency_code',
        'original_filename', 'file_sha256', 'uploaded_by', 'row_count',
        'gross_total_minor', 'fee_total_minor', 'net_total_minor', 'matched_count', 'review_count',
    ];

    protected function casts(): array
    {
        return [
            'row_count' => 'integer', 'gross_total_minor' => 'integer',
            'fee_total_minor' => 'integer', 'net_total_minor' => 'integer',
            'matched_count' => 'integer', 'review_count' => 'integer',
        ];
    }

    public function rows(): HasMany
    {
        return $this->hasMany(ProviderSettlementRow::class, 'batch_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}

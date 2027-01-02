<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryQualityCertificate extends Model
{
    protected $fillable = ['business_id', 'batch_id', 'certificate_number', 'issued_by', 'issued_at', 'inspection_result', 'inspection_summary', 'notes'];

    protected function casts(): array
    {
        return ['issued_at' => 'date', 'inspection_summary' => 'array'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(FactoryProductionBatch::class, 'batch_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}

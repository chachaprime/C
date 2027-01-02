<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryQualityDefect extends Model
{
    protected $fillable = ['business_id', 'inspection_id', 'defect_code', 'severity', 'description', 'quantity', 'disposition', 'resolution_notes', 'resolved_by', 'resolved_at'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'resolved_at' => 'datetime'];
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(FactoryQualityInspection::class, 'inspection_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}

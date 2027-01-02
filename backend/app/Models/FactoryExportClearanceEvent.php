<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryExportClearanceEvent extends Model
{
    protected $fillable = [
        'clearance_record_id', 'business_id', 'recorded_by', 'from_status',
        'to_status', 'customs_location', 'notes', 'occurred_at',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }

    public function clearanceRecord(): BelongsTo { return $this->belongsTo(FactoryExportClearanceRecord::class, 'clearance_record_id'); }
    public function recorder(): BelongsTo { return $this->belongsTo(User::class, 'recorded_by'); }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FactoryExportClearanceRecord extends Model
{
    protected $fillable = [
        'business_id', 'export_document_id', 'declaration_number', 'customs_office',
        'broker_name', 'submission_date', 'status', 'inspection_required',
        'inspection_date', 'cleared_at', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'submission_date' => 'date',
            'inspection_date' => 'date',
            'inspection_required' => 'boolean',
            'cleared_at' => 'datetime',
        ];
    }

    public function exportDocument(): BelongsTo { return $this->belongsTo(FactoryExportDocument::class, 'export_document_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function events(): HasMany { return $this->hasMany(FactoryExportClearanceEvent::class, 'clearance_record_id')->orderBy('occurred_at'); }
}

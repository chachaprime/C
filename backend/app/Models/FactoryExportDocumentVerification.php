<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryExportDocumentVerification extends Model
{
    protected $fillable = [
        'business_id', 'export_document_id', 'document_type', 'reference_number', 'file_name',
        'status', 'verified_by', 'verified_at', 'notes',
    ];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime'];
    }

    public function exportDocument(): BelongsTo { return $this->belongsTo(FactoryExportDocument::class, 'export_document_id'); }
    public function verifier(): BelongsTo { return $this->belongsTo(User::class, 'verified_by'); }
}

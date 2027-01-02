<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryCertificateOfOrigin extends Model
{
    protected $table = 'factory_certificates_of_origin';

    protected $fillable = [
        'business_id', 'export_document_id', 'certificate_reference', 'declaration_date',
        'exporter_name', 'exporter_address', 'consignee_name', 'consignee_address',
        'origin_country', 'destination_country', 'origin_criterion', 'issuing_authority',
        'status', 'remarks', 'prepared_by',
    ];

    protected function casts(): array
    {
        return ['declaration_date' => 'date'];
    }

    public function exportDocument(): BelongsTo
    {
        return $this->belongsTo(FactoryExportDocument::class, 'export_document_id');
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }
}

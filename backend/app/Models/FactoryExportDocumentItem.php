<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryExportDocumentItem extends Model
{
    protected $fillable = [
        'export_document_id', 'product_id', 'product_name', 'sku', 'hs_code',
        'country_of_origin', 'unit_of_measure', 'quantity', 'unit_value', 'line_total',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_value' => 'decimal:2', 'line_total' => 'decimal:2'];
    }

    public function document(): BelongsTo { return $this->belongsTo(FactoryExportDocument::class, 'export_document_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
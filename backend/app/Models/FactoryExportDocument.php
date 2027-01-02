<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FactoryExportDocument extends Model
{
    protected $fillable = [
        'business_id', 'dispatch_id', 'invoice_number', 'invoice_date', 'seller_name',
        'seller_address', 'buyer_name', 'buyer_address', 'origin_country', 'destination_country',
        'incoterm', 'currency_code', 'freight_amount', 'insurance_amount', 'other_charges',
        'subtotal', 'grand_total', 'declaration_notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'freight_amount' => 'decimal:2',
            'insurance_amount' => 'decimal:2',
            'other_charges' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'grand_total' => 'decimal:2',
        ];
    }

    public function dispatch(): BelongsTo { return $this->belongsTo(FactoryDispatch::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function item(): HasOne { return $this->hasOne(FactoryExportDocumentItem::class, 'export_document_id'); }
    public function certificateOfOrigin(): HasOne { return $this->hasOne(FactoryCertificateOfOrigin::class, 'export_document_id'); }
}
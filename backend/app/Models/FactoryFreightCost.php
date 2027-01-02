<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryFreightCost extends Model
{
    protected $table = 'factory_freight_costs';

    protected $fillable = [
        'business_id','dispatch_id','export_document_id','charge_type','vendor_name',
        'reference_number','invoice_date','due_date','currency_code','amount',
        'paid_amount','payment_status','notes','created_by',
    ];

    protected function casts(): array
    {
        return ['invoice_date'=>'date','due_date'=>'date','amount'=>'decimal:2','paid_amount'=>'decimal:2'];
    }

    public function dispatch(): BelongsTo { return $this->belongsTo(FactoryDispatch::class); }
    public function exportDocument(): BelongsTo { return $this->belongsTo(FactoryExportDocument::class, 'export_document_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}

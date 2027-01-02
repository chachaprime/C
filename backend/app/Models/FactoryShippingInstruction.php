<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryShippingInstruction extends Model
{
    protected $table = 'factory_shipping_instructions';
    protected $fillable = ['business_id','dispatch_id','export_document_id','booking_reference','shipping_line','vessel_name','voyage_number','port_of_loading','port_of_discharge','container_number','container_type','seal_number','package_count','gross_weight_kg','net_weight_kg','measurement_cbm','cargo_description','shipping_marks','shipper_name','shipper_address','consignee_name','consignee_address','notify_party','cargo_ready_date','etd','eta','special_handling','created_by'];
    protected function casts(): array { return ['cargo_ready_date'=>'date','etd'=>'date','eta'=>'date','gross_weight_kg'=>'decimal:3','net_weight_kg'=>'decimal:3','measurement_cbm'=>'decimal:3']; }
    public function dispatch(): BelongsTo { return $this->belongsTo(FactoryDispatch::class); }
    public function exportDocument(): BelongsTo { return $this->belongsTo(FactoryExportDocument::class, 'export_document_id'); }
}

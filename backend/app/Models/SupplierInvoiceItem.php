<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class SupplierInvoiceItem extends Model {
 protected $fillable=['supplier_invoice_id','purchase_order_item_id','quantity_invoiced','unit_cost_minor','line_total_minor'];
 protected function casts(): array { return ['quantity_invoiced'=>'integer','unit_cost_minor'=>'integer','line_total_minor'=>'integer']; }
 public function purchaseOrderItem(): BelongsTo { return $this->belongsTo(PurchaseOrderItem::class); }
}
<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class InventoryCostLayer extends Model {
 protected $fillable=['business_id','warehouse_id','product_id','product_variant_id','supplier_invoice_id','supplier_invoice_item_id','currency_code','quantity_received','quantity_remaining','unit_cost_minor','remaining_value_minor','received_at'];
 protected function casts(): array { return ['quantity_received'=>'integer','quantity_remaining'=>'integer','unit_cost_minor'=>'integer','remaining_value_minor'=>'integer','received_at'=>'immutable_datetime']; }
 public function product(): BelongsTo { return $this->belongsTo(Product::class); }
 public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class,'product_variant_id'); }
 public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
 public function invoice(): BelongsTo { return $this->belongsTo(SupplierInvoice::class,'supplier_invoice_id'); }
 public function invoiceItem(): BelongsTo { return $this->belongsTo(SupplierInvoiceItem::class,'supplier_invoice_item_id'); }
}
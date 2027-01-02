<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class SupplierInvoice extends Model {
 protected $fillable=['business_id','supplier_id','purchase_order_id','invoice_number','currency_code','total_minor','paid_minor','invoice_date','due_date','status','evidence_note','created_by','reviewed_by','reviewed_at'];
 protected function casts(): array { return ['total_minor'=>'integer','paid_minor'=>'integer','invoice_date'=>'date','due_date'=>'date','reviewed_at'=>'immutable_datetime']; }
 public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
 public function purchaseOrder(): BelongsTo { return $this->belongsTo(PurchaseOrder::class); }
 public function items(): HasMany { return $this->hasMany(SupplierInvoiceItem::class); }
 public function payments(): HasMany { return $this->hasMany(SupplierInvoicePayment::class); }
 public function events(): HasMany { return $this->hasMany(SupplierInvoiceEvent::class); }
}
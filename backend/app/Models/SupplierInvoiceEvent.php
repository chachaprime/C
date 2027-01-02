<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class SupplierInvoiceEvent extends Model {
 public $timestamps=false;
 protected $fillable=['supplier_invoice_id','event_type','from_status','to_status','note','actor_id','created_at'];
 protected function casts(): array { return ['created_at'=>'immutable_datetime']; }
 public function invoice(): BelongsTo { return $this->belongsTo(SupplierInvoice::class,'supplier_invoice_id'); }
 public function actor(): BelongsTo { return $this->belongsTo(User::class,'actor_id'); }
}
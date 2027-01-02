<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class SupplierInvoicePayment extends Model {
 protected $fillable=['supplier_invoice_id','bank_account_ref','bank_transaction_reference','currency_code','amount_minor','value_date','statement_file_sha256','recorded_by','recorded_at'];
 protected function casts(): array { return ['amount_minor'=>'integer','value_date'=>'date','recorded_at'=>'immutable_datetime']; }
 public function invoice(): BelongsTo { return $this->belongsTo(SupplierInvoice::class,'supplier_invoice_id'); }
}
<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Supplier extends Model {
 protected $fillable=['business_id','supplier_code','name','contact_name','email','phone','country_code','tax_registration_ref','address','status','created_by'];
 public function business(): BelongsTo { return $this->belongsTo(Business::class); }
 public function purchaseOrders(): HasMany { return $this->hasMany(PurchaseOrder::class); }
}
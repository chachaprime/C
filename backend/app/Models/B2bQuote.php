<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class B2bQuote extends Model {
 protected $fillable=['rfq_id','supplier_business_id','quote_number','currency_code','total_minor','valid_until','lead_time_days','incoterm','terms','items','status','revision','created_by'];
 protected function casts():array{return ['items'=>'array','valid_until'=>'date','total_minor'=>'integer'];}
 public function rfq():BelongsTo{return $this->belongsTo(B2bRfq::class,'rfq_id');}
 public function supplier():BelongsTo{return $this->belongsTo(Business::class,'supplier_business_id');}
}
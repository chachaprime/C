<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class B2bRfq extends Model {
 protected $fillable=['buyer_business_id','rfq_number','title','description','currency_code','needed_by','destination_country','destination_city','status','accepted_quote_id','created_by'];
 protected function casts():array{return ['needed_by'=>'date'];}
 public function buyer():BelongsTo{return $this->belongsTo(Business::class,'buyer_business_id');}
 public function items():HasMany{return $this->hasMany(B2bRfqItem::class,'rfq_id');}
 public function quotes():HasMany{return $this->hasMany(B2bQuote::class,'rfq_id');}
 public function messages():HasMany{return $this->hasMany(B2bRfqMessage::class,'rfq_id');}
}
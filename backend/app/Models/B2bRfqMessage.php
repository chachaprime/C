<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class B2bRfqMessage extends Model {
 protected $fillable=['rfq_id','sender_business_id','sender_user_id','message'];
 public function senderBusiness():BelongsTo{return $this->belongsTo(Business::class,'sender_business_id');}
}
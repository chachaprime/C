<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class B2bRfqItem extends Model {
 protected $fillable=['rfq_id','product_name','specification','sku','quantity','unit'];
 public function rfq():BelongsTo{return $this->belongsTo(B2bRfq::class,'rfq_id');}
}
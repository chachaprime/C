<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class GoodsReceiptItem extends Model {
 protected $fillable=['goods_receipt_id','purchase_order_item_id','quantity_received','batch_number','expiry_date'];
 protected function casts(): array { return ['quantity_received'=>'integer','expiry_date'=>'date']; }
 public function receipt(): BelongsTo { return $this->belongsTo(GoodsReceipt::class,'goods_receipt_id'); }
 public function purchaseOrderItem(): BelongsTo { return $this->belongsTo(PurchaseOrderItem::class); }
}
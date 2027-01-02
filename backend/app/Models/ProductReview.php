<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductReview extends Model
{
    protected $fillable = ['product_id', 'user_id', 'order_item_id', 'rating', 'title', 'body', 'status', 'reviewed_by', 'reviewed_at', 'moderation_note'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'rating' => 'integer'];
    }

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function orderItem(): BelongsTo { return $this->belongsTo(OrderItem::class); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderDeliveryRating extends Model
{
    protected $fillable = [
        'delivery_assignment_id', 'order_id', 'customer_id', 'rider_id',
        'rating', 'comment', 'status', 'moderated_by', 'moderated_at', 'moderation_note',
    ];

    protected function casts(): array
    {
        return ['rating' => 'integer', 'moderated_at' => 'immutable_datetime'];
    }

    public function deliveryAssignment(): BelongsTo { return $this->belongsTo(DeliveryAssignment::class); }
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function customer(): BelongsTo { return $this->belongsTo(User::class, 'customer_id'); }
    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function moderator(): BelongsTo { return $this->belongsTo(User::class, 'moderated_by'); }
}

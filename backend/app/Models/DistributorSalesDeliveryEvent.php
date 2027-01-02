<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DistributorSalesDeliveryEvent extends Model
{
    protected $fillable = ['delivery_id', 'from_status', 'to_status', 'note', 'actor_id'];

    public function delivery(): BelongsTo { return $this->belongsTo(DistributorSalesDelivery::class, 'delivery_id'); }
    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_id'); }
}

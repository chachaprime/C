<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerStoreCreditTransaction extends Model
{
    protected $fillable = ['user_id','order_id','created_by','entry_type','amount_minor','currency_code','description','idempotency_key'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}

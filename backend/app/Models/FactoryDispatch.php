<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FactoryDispatch extends Model
{
    protected $fillable = [
        'business_id', 'batch_id', 'warehouse_id', 'dispatch_number', 'quantity', 'carrier',
        'tracking_number', 'public_tracking_code', 'destination_name', 'destination_address', 'destination_country',
        'status', 'created_by', 'shipped_at', 'delivered_at', 'notes',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'shipped_at' => 'datetime', 'delivered_at' => 'datetime'];
    }

    public function batch(): BelongsTo { return $this->belongsTo(FactoryProductionBatch::class, 'batch_id'); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function events(): HasMany { return $this->hasMany(FactoryDispatchEvent::class, 'dispatch_id')->orderBy('occurred_at'); }
}
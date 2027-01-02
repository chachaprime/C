<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryDispatchEvent extends Model
{
    protected $fillable = ['dispatch_id', 'business_id', 'recorded_by', 'status', 'location', 'notes', 'occurred_at'];
    protected function casts(): array { return ['occurred_at' => 'datetime']; }
    public function dispatch(): BelongsTo { return $this->belongsTo(FactoryDispatch::class, 'dispatch_id'); }
    public function recorder(): BelongsTo { return $this->belongsTo(User::class, 'recorded_by'); }
}
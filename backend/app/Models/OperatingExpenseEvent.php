<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OperatingExpenseEvent extends Model
{
    public $timestamps = false;
    protected $fillable = ['expense_id', 'event_type', 'from_status', 'to_status', 'note', 'actor_id', 'created_at'];
    protected function casts(): array { return ['created_at' => 'immutable_datetime']; }
    public function expense(): BelongsTo { return $this->belongsTo(OperatingExpense::class, 'expense_id'); }
    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_id'); }
}

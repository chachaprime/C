<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionRuleEvent extends Model
{
    protected $fillable = [
        'commission_rule_id', 'event_type', 'previous_rate', 'new_rate',
        'previous_active', 'new_active', 'note', 'actor_id',
    ];

    protected function casts(): array
    {
        return [
            'previous_rate' => 'decimal:2',
            'new_rate' => 'decimal:2',
            'previous_active' => 'boolean',
            'new_active' => 'boolean',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(CommissionRule::class, 'commission_rule_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderIncentiveAward extends Model
{
    protected $fillable = [
        'rule_id', 'rider_id', 'period_start', 'period_end', 'currency_code',
        'assigned_count', 'completed_count', 'success_rate_basis_points',
        'published_rating_count', 'average_rating_tenths', 'amount_minor',
        'status', 'metrics_snapshot', 'reviewed_by', 'reviewed_at',
        'review_note', 'earning_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'assigned_count' => 'integer',
            'completed_count' => 'integer',
            'success_rate_basis_points' => 'integer',
            'published_rating_count' => 'integer',
            'average_rating_tenths' => 'integer',
            'amount_minor' => 'integer',
            'metrics_snapshot' => 'array',
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    public function rule(): BelongsTo { return $this->belongsTo(RiderIncentiveRule::class, 'rule_id'); }
    public function rider(): BelongsTo { return $this->belongsTo(User::class, 'rider_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function earningEntry(): BelongsTo { return $this->belongsTo(RiderEarningEntry::class, 'earning_entry_id'); }
}

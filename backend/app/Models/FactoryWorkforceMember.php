<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FactoryWorkforceMember extends Model
{
    protected $fillable = [
        'business_id', 'employee_code', 'full_name', 'job_title',
        'primary_skill', 'hourly_rate', 'pay_currency_code', 'status', 'joined_at', 'notes',
    ];

    protected function casts(): array
    {
        return ['joined_at' => 'date', 'hourly_rate' => 'decimal:2'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(FactoryWorkforceShift::class, 'workforce_member_id');
    }
}

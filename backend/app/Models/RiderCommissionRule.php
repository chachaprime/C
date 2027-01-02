<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderCommissionRule extends Model
{
    protected $fillable = ['delivery_type', 'currency_code', 'commission_amount_minor', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['commission_amount_minor' => 'integer', 'is_active' => 'boolean'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

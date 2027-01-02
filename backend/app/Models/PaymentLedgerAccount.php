<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentLedgerAccount extends Model
{
    protected $fillable = [
        'account_code', 'account_name', 'account_type', 'normal_balance',
        'description', 'is_system', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_active' => 'boolean'];
    }

    public function postings(): HasMany
    {
        return $this->hasMany(PaymentLedgerPosting::class, 'account_code', 'account_code');
    }
}

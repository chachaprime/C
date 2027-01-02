<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FranchiseRoyaltyPolicy extends Model
{
    protected $fillable = ['franchise_business_id', 'rate_basis_points', 'fixed_monthly_fee_minor', 'currency_code', 'effective_from', 'status', 'notes', 'updated_by'];
    protected function casts(): array { return ['effective_from' => 'date', 'rate_basis_points' => 'integer', 'fixed_monthly_fee_minor' => 'integer']; }
    public function franchise(): BelongsTo { return $this->belongsTo(Business::class, 'franchise_business_id'); }
}

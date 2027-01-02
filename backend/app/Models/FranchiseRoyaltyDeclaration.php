<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FranchiseRoyaltyDeclaration extends Model
{
    protected $fillable = ['franchise_business_id', 'branch_id', 'period_start', 'period_end', 'currency_code', 'gross_sales_minor', 'sales_source', 'verified_order_count', 'sales_calculated_at', 'rate_basis_points', 'fixed_fee_minor', 'royalty_amount_minor', 'status', 'declaration_note', 'review_note', 'declared_by', 'reviewed_by', 'reviewed_at'];
    protected function casts(): array { return ['period_start' => 'date', 'period_end' => 'date', 'gross_sales_minor' => 'integer', 'verified_order_count' => 'integer', 'sales_calculated_at' => 'immutable_datetime', 'rate_basis_points' => 'integer', 'fixed_fee_minor' => 'integer', 'royalty_amount_minor' => 'integer', 'reviewed_at' => 'immutable_datetime']; }
    public function franchise(): BelongsTo { return $this->belongsTo(Business::class, 'franchise_business_id'); }
    public function branch(): BelongsTo { return $this->belongsTo(FranchiseBranch::class, 'branch_id'); }
    public function declarer(): BelongsTo { return $this->belongsTo(User::class, 'declared_by'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}

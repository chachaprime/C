<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DistributorRetailerCreditEntry extends Model
{
    protected $table = 'distributor_retailer_credit_ledger';
    protected $fillable = ['retailer_link_id', 'sales_order_id', 'entry_type', 'amount_minor', 'balance_before_minor', 'balance_after_minor', 'currency_code', 'reference', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'balance_before_minor' => 'integer', 'balance_after_minor' => 'integer'];
    }

    public function retailerLink(): BelongsTo { return $this->belongsTo(DistributorRetailer::class, 'retailer_link_id'); }
    public function salesOrder(): BelongsTo { return $this->belongsTo(DistributorSalesOrder::class, 'sales_order_id'); }
}

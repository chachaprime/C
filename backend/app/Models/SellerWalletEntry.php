<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellerWalletEntry extends Model
{
    protected $fillable = [
        'wallet_account_id', 'business_id', 'order_id', 'order_item_id',
        'ledger_journal_id', 'entry_type', 'direction', 'amount_minor',
        'currency_code', 'source_type', 'source_id', 'description', 'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'posted_at' => 'immutable_datetime',
        ];
    }

    public function walletAccount(): BelongsTo
    {
        return $this->belongsTo(SellerWalletAccount::class, 'wallet_account_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function ledgerJournal(): BelongsTo
    {
        return $this->belongsTo(PaymentLedgerJournal::class, 'ledger_journal_id');
    }
}

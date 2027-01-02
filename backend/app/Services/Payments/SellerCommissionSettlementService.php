<?php

namespace App\Services\Payments;

use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentLedgerJournal;
use App\Models\SellerWalletAccount;
use App\Models\SellerWalletEntry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SellerCommissionSettlementService
{
    /**
     * Post one paid and delivered seller item to the seller wallet and the
     * double-entry ledger. Shipping and tax are deliberately excluded.
     */
    public function settleDeliveredItem(int $orderItemId): SellerWalletEntry
    {
        return DB::transaction(function () use ($orderItemId): SellerWalletEntry {
            $item = OrderItem::query()->whereKey($orderItemId)->lockForUpdate()->firstOrFail();
            $order = Order::query()->whereKey($item->order_id)->lockForUpdate()->firstOrFail();

            if ($item->business_id === null
                || $item->fulfillment_status !== 'delivered'
                || strtolower((string) $order->payment_status) !== 'paid') {
                throw new InvalidArgumentException('Only paid orders with delivered seller items can be settled.');
            }

            $existing = SellerWalletEntry::query()
                ->where('source_type', 'order_item_commission_settlement')
                ->where('source_id', $item->id)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $rule = CommissionRule::query()
                ->where('business_id', $item->business_id)
                ->whereDate('effective_from', '<=', $order->created_at->toDateString())
                ->where(function ($query) use ($order): void {
                    $query->whereNull('effective_to')
                        ->orWhereDate('effective_to', '>=', $order->created_at->toDateString());
                })
                ->where(function ($query): void {
                    $query->where('is_active', true)->orWhereNotNull('effective_to');
                })
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->first();

            if ($rule === null) {
                throw new InvalidArgumentException('No effective commission rule exists for this seller item.');
            }

            $grossMinor = $this->toMinorUnits((string) $item->line_total);
            $rateBasisPoints = $this->rateToBasisPoints((string) $rule->commission_rate);
            if ($grossMinor < 1 || $rateBasisPoints < 0 || $rateBasisPoints > 10000) {
                throw new InvalidArgumentException('Seller item amount or commission rate is invalid.');
            }

            $commissionMinor = intdiv(($grossMinor * $rateBasisPoints) + 5000, 10000);
            $sellerNetMinor = $grossMinor - $commissionMinor;
            if ($sellerNetMinor < 0) {
                throw new InvalidArgumentException('Commission exceeds seller item proceeds.');
            }

            $currency = strtoupper((string) $order->currency_code);
            $wallet = SellerWalletAccount::query()->firstOrCreate(
                ['business_id' => $item->business_id, 'currency_code' => $currency],
                ['status' => 'active'],
            );
            $wallet = SellerWalletAccount::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            if ($wallet->status !== 'active') {
                throw new InvalidArgumentException('Seller wallet is not active.');
            }

            $now = now();
            $journal = PaymentLedgerJournal::query()->create([
                'journal_number' => 'CH-SELLER-'.$item->id,
                'source_type' => 'seller_item_commission_settlement',
                'source_id' => $item->id,
                'order_id' => $order->id,
                'currency_code' => $currency,
                'effective_at' => $now,
                'recorded_at' => $now,
                'status' => 'posted',
                'metadata' => [
                    'order_item_id' => $item->id,
                    'business_id' => $item->business_id,
                    'commission_rule_id' => $rule->id,
                    'commission_rate' => (string) $rule->commission_rate,
                    'gross_minor' => $grossMinor,
                    'commission_minor' => $commissionMinor,
                    'seller_net_minor' => $sellerNetMinor,
                ],
            ]);

            $postings = [
                [
                    'account_code' => 'customer_funds_payable',
                    'direction' => 'debit',
                    'amount_minor' => $grossMinor,
                ],
            ];

            if ($sellerNetMinor > 0) {
                $postings[] = [
                    'account_code' => 'seller_wallet_payable',
                    'direction' => 'credit',
                    'amount_minor' => $sellerNetMinor,
                ];
            }

            if ($commissionMinor > 0) {
                $postings[] = [
                    'account_code' => 'marketplace_commission_revenue',
                    'direction' => 'credit',
                    'amount_minor' => $commissionMinor,
                ];
            }

            $journal->postings()->createMany(array_map(
                fn (array $posting): array => [
                    ...$posting,
                    'currency_code' => $currency,
                    'created_at' => $now,
                ],
                $postings,
            ));

            return SellerWalletEntry::query()->create([
                'wallet_account_id' => $wallet->id,
                'business_id' => $item->business_id,
                'order_id' => $order->id,
                'order_item_id' => $item->id,
                'ledger_journal_id' => $journal->id,
                'entry_type' => 'sale_proceeds',
                'direction' => 'credit',
                'amount_minor' => $sellerNetMinor,
                'currency_code' => $currency,
                'source_type' => 'order_item_commission_settlement',
                'source_id' => $item->id,
                'description' => 'Delivered item proceeds after marketplace commission.',
                'posted_at' => $now,
            ]);
        }, attempts: 3);
    }

    private function toMinorUnits(string $amount): int
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw new InvalidArgumentException('Order item amount must be a non-negative decimal with at most two places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = str_pad($fraction, 2, '0');
        return ((int) $whole * 100) + (int) $fraction;
    }

    private function rateToBasisPoints(string $rate): int
    {
        if (! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $rate)) {
            throw new InvalidArgumentException('Commission rate format is invalid.');
        }

        [$whole, $fraction] = array_pad(explode('.', $rate, 2), 2, '');
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }
}

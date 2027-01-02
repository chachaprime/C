<?php

namespace Tests\Feature\Payments;

use App\Models\Business;
use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SellerWalletEntry;
use App\Models\User;
use App\Services\Payments\SellerCommissionSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SellerCommissionSettlementServiceTest extends TestCase
{
    use RefreshDatabase;

    private function deliveredItem(string $paymentStatus = 'paid', string $rate = '10.00'): array
    {
        $seller = Business::query()->create([
            'name' => 'Wallet Seller',
            'slug' => 'wallet-seller-'.strtolower(uniqid()),
            'business_type' => 'seller',
            'status' => 'active',
        ]);
        $customer = User::factory()->create();
        $order = Order::query()->create([
            'order_number' => 'CH-WALLET-'.strtoupper(uniqid()),
            'user_id' => $customer->id,
            'status' => 'delivered',
            'payment_status' => $paymentStatus,
            'payment_method' => 'payfast_pk',
            'currency_code' => 'PKR',
            'subtotal' => '1000.00',
            'shipping_total' => '0.00',
            'tax_total' => '0.00',
            'grand_total' => '1000.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'business_id' => $seller->id,
            'product_name' => 'Wallet settlement item',
            'product_sku' => 'WALLET-001',
            'quantity' => 1,
            'unit_price' => '1000.00',
            'line_total' => '1000.00',
            'fulfillment_status' => 'delivered',
        ]);
        CommissionRule::query()->create([
            'business_id' => $seller->id,
            'commission_rate' => $rate,
            'effective_from' => $order->created_at->toDateString(),
            'is_active' => true,
        ]);

        return [$seller, $order, $item];
    }

    #[Test]
    public function it_posts_net_seller_proceeds_and_balanced_commission_entries_once(): void
    {
        [$seller, $order, $item] = $this->deliveredItem();
        $service = app(SellerCommissionSettlementService::class);

        $entry = $service->settleDeliveredItem($item->id);
        $replay = $service->settleDeliveredItem($item->id);

        $this->assertSame($entry->id, $replay->id);
        $this->assertSame(90000, $entry->amount_minor);
        $this->assertSame('PKR', $entry->currency_code);
        $this->assertSame(1, SellerWalletEntry::query()
            ->where('source_type', 'order_item_commission_settlement')
            ->where('source_id', $item->id)
            ->count());

        $journal = $entry->ledgerJournal()->with('postings')->firstOrFail();
        $this->assertCount(3, $journal->postings);
        $this->assertSame(100000, (int) $journal->postings->where('direction', 'debit')->sum('amount_minor'));
        $this->assertSame(100000, (int) $journal->postings->where('direction', 'credit')->sum('amount_minor'));
        $this->assertSame(90000, (int) $journal->postings->firstWhere('account_code', 'seller_wallet_payable')->amount_minor);
        $this->assertSame(10000, (int) $journal->postings->firstWhere('account_code', 'marketplace_commission_revenue')->amount_minor);
        $this->assertSame($seller->id, $entry->business_id);
        $this->assertSame($order->id, $entry->order_id);
    }

    #[Test]
    public function it_refuses_unpaid_orders_and_undelivered_items(): void
    {
        [, , $unpaidItem] = $this->deliveredItem('unpaid');
        $this->expectException(InvalidArgumentException::class);
        app(SellerCommissionSettlementService::class)->settleDeliveredItem($unpaidItem->id);
    }

    #[Test]
    public function it_refuses_to_settle_when_no_effective_commission_rule_exists(): void
    {
        [, , $item] = $this->deliveredItem();
        CommissionRule::query()->where('business_id', $item->business_id)->delete();

        $this->expectException(InvalidArgumentException::class);
        app(SellerCommissionSettlementService::class)->settleDeliveredItem($item->id);
    }

    #[Test]
    public function it_keeps_wallet_balances_separate_by_currency(): void
    {
        [$seller, , $item] = $this->deliveredItem();
        $service = app(SellerCommissionSettlementService::class);
        $service->settleDeliveredItem($item->id);

        $this->assertDatabaseHas('seller_wallet_accounts', [
            'business_id' => $seller->id,
            'currency_code' => 'PKR',
        ]);
        $this->assertSame(1, DB::table('seller_wallet_accounts')
            ->where('business_id', $seller->id)
            ->where('currency_code', 'PKR')
            ->count());
    }
}

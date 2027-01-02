<?php

namespace Tests\Feature\Api;

use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\LoyaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoyaltyServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_points_are_awarded_once_after_every_item_is_delivered(): void
    {
        $user = User::factory()->create();
        $order = Order::query()->create(['order_number' => 'LOY-'.uniqid(), 'user_id' => $user->id, 'status' => 'delivered', 'payment_status' => 'paid', 'currency_code' => 'USD', 'subtotal' => 100, 'discount_total' => 10, 'grand_total' => 90, 'shipping_address' => []]);
        OrderItem::query()->create(['order_id' => $order->id, 'product_name' => 'One', 'quantity' => 1, 'unit_price' => 50, 'line_total' => 50, 'fulfillment_status' => 'delivered']);
        OrderItem::query()->create(['order_id' => $order->id, 'product_name' => 'Two', 'quantity' => 1, 'unit_price' => 50, 'line_total' => 50, 'fulfillment_status' => 'delivered']);

        $service = app(LoyaltyService::class);
        $service->awardForDeliveredOrder($order);
        $service->awardForDeliveredOrder($order);

        $this->assertSame(90, $service->balance((int) $user->id));
        $this->assertSame(1, LoyaltyTransaction::query()->where('order_id', $order->id)->where('entry_type', 'earn')->count());
    }

    public function test_customer_can_redeem_points_within_configured_basket_limit(): void
    {
        $user = User::factory()->create();
        LoyaltyTransaction::query()->create(['user_id' => $user->id, 'entry_type' => 'adjustment', 'points' => 1000, 'description' => 'Test opening balance']);
        $order = Order::query()->create(['order_number' => 'LOY-'.uniqid(), 'user_id' => $user->id, 'status' => 'pending', 'payment_status' => 'unpaid', 'currency_code' => 'USD', 'subtotal' => 100, 'grand_total' => 100, 'shipping_address' => []]);
        $service = app(LoyaltyService::class);
        $redemption = $service->calculateRedemption((int) $user->id, 1000, 100);
        $this->assertSame(1000, $redemption['points']);
        $this->assertSame(10.0, $redemption['discount']);
        $service->redeemForOrder((int) $user->id, $order, $redemption['points']);
        $this->assertSame(0, $service->balance((int) $user->id));
    }
}

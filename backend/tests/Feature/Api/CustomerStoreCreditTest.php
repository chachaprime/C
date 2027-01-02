<?php

namespace Tests\Feature\Api;

use App\Models\CustomerStoreCreditTransaction;
use App\Models\Order;
use App\Models\User;
use App\Services\CustomerStoreCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CustomerStoreCreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_adjustments_are_idempotent_and_currency_scoped(): void
    {
        $user = User::factory()->create();
        $service = app(CustomerStoreCreditService::class);
        $first = $service->adjust($user->id, 12500, 'USD', 'Service recovery', 'credit-001');
        $replay = $service->adjust($user->id, 12500, 'USD', 'Service recovery', 'credit-001');
        $this->assertSame($first->id, $replay->id);
        $this->assertSame(12500, $service->balance($user->id, 'USD'));
        $this->assertSame(0, $service->balance($user->id, 'PKR'));
        $this->assertSame(1, CustomerStoreCreditTransaction::query()->where('user_id',$user->id)->count());
    }

    public function test_debit_cannot_make_customer_store_credit_negative(): void
    {
        $user = User::factory()->create();
        $service = app(CustomerStoreCreditService::class);
        $service->adjust($user->id, 5000, 'USD', 'Opening credit', 'credit-002');
        try {
            $service->adjust($user->id, -6000, 'USD', 'Debit', 'debit-001');
            $this->fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount_minor', $exception->errors());
        }
        $this->assertSame(5000, $service->balance($user->id, 'USD'));
    }

    public function test_order_redemption_and_cancel_restore_are_idempotent(): void
    {
        $user = User::factory()->create();
        $service = app(CustomerStoreCreditService::class);
        $order = Order::query()->create([
            'user_id' => $user->id, 'order_number' => 'TEST-STORE-CREDIT-42', 'status' => 'pending',
            'payment_status' => 'unpaid', 'payment_method' => 'cash_on_delivery', 'currency_code' => 'USD',
            'subtotal' => 50, 'shipping_total' => 0, 'tax_total' => 0, 'grand_total' => 50,
            'shipping_address' => ['city' => 'Test City'],
        ]);
        $service->adjust($user->id, 10000, 'USD', 'Opening credit', 'credit-003');
        $debit = $service->redeemForOrder($user->id, $order->id, 'USD', 3500);
        $replay = $service->redeemForOrder($user->id, $order->id, 'USD', 3500);
        $this->assertSame($debit->id, $replay->id);
        $this->assertSame(6500, $service->balance($user->id, 'USD'));
        $restored = $service->restoreForCancelledOrder($user->id, $order->id, 'USD', 3500);
        $restoredAgain = $service->restoreForCancelledOrder($user->id, $order->id, 'USD', 3500);
        $this->assertNotNull($restored);
        $this->assertSame($restored->id, $restoredAgain->id);
        $this->assertSame(10000, $service->balance($user->id, 'USD'));
    }

    public function test_order_credit_cannot_be_restored_without_a_matching_redemption(): void
    {
        $user = User::factory()->create();
        $service = app(CustomerStoreCreditService::class);
        $this->assertNull($service->restoreForCancelledOrder($user->id, 77, 'USD', 1000));
        $this->assertSame(0, $service->balance($user->id, 'USD'));
    }
}

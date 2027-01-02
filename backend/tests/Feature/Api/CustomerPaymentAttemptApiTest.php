<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerPaymentAttemptApiTest extends TestCase
{
    use RefreshDatabase;

    private function orderFor(User $user): Order
    {
        return $user->orders()->create([
            'order_number' => 'CH-PAY-'.strtoupper(uniqid()),
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'payfast_pk',
            'currency_code' => 'PKR',
            'subtotal' => '500.00',
            'shipping_total' => '50.00',
            'tax_total' => '0.00',
            'grand_total' => '550.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
    }

    private function enablePayFastSandbox(): void
    {
        config([
            'payfast.enabled' => true,
            'payfast.mode' => 'sandbox',
            'payfast.merchant_id' => 'sandbox-merchant-id',
            'payfast.secured_key' => 'sandbox-secured-key',
        ]);
    }

    public function test_customer_can_reserve_a_sandbox_attempt_for_their_own_order_without_starting_checkout(): void
    {
        $this->enablePayFastSandbox();
        $user = User::factory()->create();
        $order = $this->orderFor($user);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'customer-checkout-0001')
            ->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
                'provider_code' => 'payfast_pk',
            ]);

        $response->assertAccepted()
            ->assertJsonPath('checkout_started', false)
            ->assertJsonPath('attempt.amount_minor', 55000)
            ->assertJsonPath('attempt.currency_code', 'PKR')
            ->assertJsonPath('attempt.status', 'pending')
            ->assertJsonPath('attempt.checkout_url', null);

        $this->assertDatabaseHas('payment_attempts', [
            'order_id' => $order->id,
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'payfast-pk-default',
            'idempotency_key' => 'customer-checkout-0001',
            'amount_minor' => 55000,
        ]);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertStringNotContainsString('sandbox-secured-key', $response->getContent());
    }

    public function test_customer_cannot_start_payfast_for_a_cash_on_delivery_order(): void
    {
        $this->enablePayFastSandbox();
        $user = User::factory()->create();
        $order = $this->orderFor($user);
        $order->update(['payment_method' => 'cod']);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'customer-checkout-cod-01')
            ->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
                'provider_code' => 'payfast_pk',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_method']);

        $this->assertDatabaseCount('payment_attempts', 0);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_customer_cannot_reserve_an_attempt_for_another_customers_order(): void
    {
        $this->enablePayFastSandbox();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = $this->orderFor($owner);

        $this->actingAs($other, 'sanctum')
            ->withHeader('Idempotency-Key', 'customer-checkout-0002')
            ->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
                'provider_code' => 'payfast_pk',
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('payment_attempts', 0);
    }

    public function test_checkout_attempt_reservation_requires_authentication(): void
    {
        $user = User::factory()->create();
        $order = $this->orderFor($user);

        $this->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
            'provider_code' => 'payfast_pk',
        ])->assertUnauthorized();
    }

    public function test_unconfigured_provider_is_rejected_without_creating_an_attempt(): void
    {
        $user = User::factory()->create();
        $order = $this->orderFor($user);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'customer-checkout-0003')
            ->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
                'provider_code' => 'payfast_pk',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('checkout_started', false);

        $this->assertDatabaseCount('payment_attempts', 0);
    }

    public function test_customer_cannot_choose_an_unregistered_provider(): void
    {
        $this->enablePayFastSandbox();
        $user = User::factory()->create();
        $order = $this->orderFor($user);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'customer-checkout-0004')
            ->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
                'provider_code' => 'unknown_provider',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('payment_attempts', 0);
    }

    public function test_idempotent_replay_returns_the_same_reserved_attempt(): void
    {
        $this->enablePayFastSandbox();
        $user = User::factory()->create();
        $order = $this->orderFor($user);

        $first = $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'customer-checkout-0005')
            ->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
                'provider_code' => 'payfast_pk',
            ])->assertAccepted()->json('attempt.id');

        $second = $this->withHeader('Idempotency-Key', 'customer-checkout-0005')
            ->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
                'provider_code' => 'payfast_pk',
            ])->assertAccepted()->json('attempt.id');

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_missing_idempotency_key_is_rejected(): void
    {
        $this->enablePayFastSandbox();
        $user = User::factory()->create();
        $order = $this->orderFor($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/customer/orders/{$order->id}/payment-attempts", [
                'provider_code' => 'payfast_pk',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('payment_attempts', 0);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerPaymentAttemptHistoryApiTest extends TestCase
{
    use RefreshDatabase;

    private function orderFor(User $user): Order
    {
        return $user->orders()->create([
            'order_number' => 'CH-HISTORY-'.strtoupper(uniqid()),
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'currency_code' => 'PKR',
            'subtotal' => '500.00',
            'shipping_total' => '50.00',
            'tax_total' => '0.00',
            'grand_total' => '550.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
    }

    private function attemptFor(Order $order, string $key, string $status = 'pending'): PaymentAttempt
    {
        return PaymentAttempt::query()->create([
            'order_id' => $order->id,
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'private-merchant-account',
            'environment' => 'sandbox',
            'idempotency_key' => $key,
            'provider_reference' => 'private-provider-reference-'.$key,
            'amount_minor' => 55000,
            'currency_code' => 'PKR',
            'status' => $status,
            'checkout_url' => 'https://private.example/checkout',
            'metadata' => ['private_note' => 'must not be exposed'],
        ]);
    }

    public function test_customer_can_view_only_safe_payment_attempt_fields_for_their_order(): void
    {
        $user = User::factory()->create();
        $order = $this->orderFor($user);
        $attempt = $this->attemptFor($order, 'history-key-0001', 'failed');

        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/customer/orders/{$order->id}/payment-attempts")
            ->assertOk()
            ->assertJsonPath('data.0.id', $attempt->id)
            ->assertJsonPath('data.0.provider_code', 'payfast_pk')
            ->assertJsonPath('data.0.environment', 'sandbox')
            ->assertJsonPath('data.0.amount_minor', 55000)
            ->assertJsonPath('data.0.currency_code', 'PKR')
            ->assertJsonPath('data.0.status', 'failed')
            ->assertJsonMissingPath('data.0.merchant_account_ref')
            ->assertJsonMissingPath('data.0.idempotency_key')
            ->assertJsonMissingPath('data.0.provider_reference')
            ->assertJsonMissingPath('data.0.checkout_url')
            ->assertJsonMissingPath('data.0.metadata');

        $content = $response->getContent();
        $this->assertStringNotContainsString('private-merchant-account', $content);
        $this->assertStringNotContainsString('private-provider-reference', $content);
        $this->assertStringNotContainsString('history-key-0001', $content);
        $this->assertStringNotContainsString('private.example', $content);
        $this->assertStringNotContainsString('must not be exposed', $content);
    }

    public function test_customer_cannot_view_payment_history_for_another_customers_order(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = $this->orderFor($owner);
        $this->attemptFor($order, 'history-key-0002');

        $this->actingAs($other, 'sanctum')
            ->getJson("/api/v1/customer/orders/{$order->id}/payment-attempts")
            ->assertNotFound();
    }

    public function test_payment_history_requires_authentication(): void
    {
        $user = User::factory()->create();
        $order = $this->orderFor($user);

        $this->getJson("/api/v1/customer/orders/{$order->id}/payment-attempts")
            ->assertUnauthorized();
    }

    public function test_order_with_no_payment_attempts_returns_an_empty_list(): void
    {
        $user = User::factory()->create();
        $order = $this->orderFor($user);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/customer/orders/{$order->id}/payment-attempts")
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_payment_attempt_history_is_newest_first(): void
    {
        $user = User::factory()->create();
        $order = $this->orderFor($user);
        $older = $this->attemptFor($order, 'history-key-0003');
        $newer = $this->attemptFor($order, 'history-key-0004', 'failed');
        $older->forceFill(['created_at' => now()->subMinute()])->save();
        $newer->forceFill(['created_at' => now()])->save();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/customer/orders/{$order->id}/payment-attempts")
            ->assertOk()
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id);
    }
}

<?php

namespace Tests\Feature\Payments;

use App\Data\Payments\PaymentAttemptStatus;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Payments\PaymentAttemptOrchestrator;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentAttemptOrchestratorTest extends TestCase
{
    use RefreshDatabase;

    private function order(string $total = '1250.50', string $currency = 'PKR', string $paymentStatus = 'unpaid'): Order
    {
        $user = User::query()->create([
            'name' => 'Payment Test',
            'email' => uniqid('payment-', true).'@example.test',
            'password' => 'test-password',
        ]);

        return Order::query()->create([
            'order_number' => 'ORD-'.strtoupper(uniqid()),
            'user_id' => $user->id,
            'status' => 'pending',
            'payment_status' => $paymentStatus,
            'payment_method' => 'payfast_pk',
            'currency_code' => $currency,
            'subtotal' => $total,
            'shipping_total' => '0.00',
            'tax_total' => '0.00',
            'grand_total' => $total,
            'shipping_address' => ['country' => 'PK'],
        ]);
    }

    private function reserve(Order $order, string $key = 'checkout-001', string $provider = 'payfast_pk'): PaymentAttempt
    {
        return app(PaymentAttemptOrchestrator::class)->reserve(
            $order,
            $provider,
            'merchant-main',
            'sandbox',
            $key,
        );
    }

    #[Test]
    public function it_reserves_an_attempt_using_exact_integer_minor_units_without_changing_order_payment_state(): void
    {
        $order = $this->order();

        $attempt = $this->reserve($order);

        $this->assertSame(125050, $attempt->amount_minor);
        $this->assertSame('PKR', $attempt->currency_code);
        $this->assertSame(PaymentAttemptStatus::Pending, $attempt->status);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertNull($attempt->provider_reference);
        $this->assertNull($attempt->checkout_url);
    }

    #[Test]
    public function it_rejects_payfast_attempts_for_orders_created_with_another_payment_method(): void
    {
        $order = $this->order();
        $order->update(['payment_method' => 'cod']);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('created with PayFast as its payment method');

        $this->reserve($order);
    }

    #[Test]
    public function it_returns_the_existing_attempt_for_an_identical_idempotent_replay(): void
    {
        $order = $this->order();

        $first = $this->reserve($order);
        $second = $this->reserve($order);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    #[Test]
    public function it_rejects_reuse_of_an_idempotency_key_for_different_provider_parameters(): void
    {
        $order = $this->order();
        $this->reserve($order);

        $this->expectException(DomainException::class);
        app(PaymentAttemptOrchestrator::class)->reserve($order, 'another_provider', 'merchant-main', 'sandbox', 'checkout-001');
    }

    #[Test]
    public function it_blocks_a_second_active_attempt_with_a_different_idempotency_key(): void
    {
        $order = $this->order();
        $this->reserve($order, 'checkout-001');

        $this->expectException(DomainException::class);
        $this->reserve($order, 'checkout-002');
    }

    #[Test]
    public function it_allows_a_new_attempt_after_a_previous_attempt_failed(): void
    {
        $order = $this->order();
        $first = $this->reserve($order);
        $first->update(['status' => PaymentAttemptStatus::Failed]);

        $second = $this->reserve($order, 'checkout-002');

        $this->assertNotSame($first->id, $second->id);
        $this->assertDatabaseCount('payment_attempts', 2);
    }

    #[Test]
    public function it_blocks_orders_that_are_not_unpaid(): void
    {
        $order = $this->order(paymentStatus: 'paid');

        $this->expectException(DomainException::class);
        $this->reserve($order);
    }

    #[Test]
    public function it_blocks_payment_attempts_for_cancelled_or_other_non_pending_orders(): void
    {
        $order = $this->order();
        $order->update(['status' => 'cancelled']);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Only pending orders can reserve a new payment attempt.');

        $this->reserve($order);
    }

    #[Test]
    public function it_rejects_zero_decimal_and_three_decimal_currencies_until_order_precision_is_upgraded(): void
    {
        foreach (['JPY', 'KWD'] as $currency) {
            $order = $this->order(currency: $currency);

            try {
                $this->reserve($order, 'checkout-'.$currency);
                $this->fail('Expected unsupported currency precision to be rejected.');
            } catch (DomainException $exception) {
                $this->assertStringContainsString('precision', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function it_rejects_zero_value_orders(): void
    {
        $order = $this->order(total: '0.00');

        $this->expectException(DomainException::class);
        $this->reserve($order);
    }
}

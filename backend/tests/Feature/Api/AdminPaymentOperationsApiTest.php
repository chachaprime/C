<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PaymentRefundRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPaymentOperationsApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], [
            'name' => 'Super Admin', 'guard_name' => 'web', 'is_system' => true,
        ]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function attempt(string $status = 'succeeded'): PaymentAttempt
    {
        $user = User::factory()->create();
        $order = $user->orders()->create([
            'order_number' => 'CH-OPS-'.strtoupper(uniqid()),
            'status' => 'pending', 'payment_status' => 'unpaid', 'payment_method' => 'payfast_pk',
            'currency_code' => 'PKR', 'subtotal' => '125.00', 'shipping_total' => '0.00',
            'tax_total' => '0.00', 'grand_total' => '125.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);

        return PaymentAttempt::query()->create([
            'order_id' => $order->id,
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'pk-sandbox',
            'environment' => 'sandbox',
            'idempotency_key' => 'attempt-'.$order->id,
            'provider_reference' => 'provider-'.$order->id,
            'amount_minor' => 12500,
            'currency_code' => 'PKR',
            'status' => $status,
        ]);
    }

    public function test_super_admin_can_filter_payment_attempts_read_only(): void
    {
        $attempt = $this->attempt('succeeded');
        $this->attempt('failed');

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/payment-operations/attempts?status=succeeded&provider_code=payfast_pk')
            ->assertOk()
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('data.data.0.id', $attempt->id)
            ->assertJsonPath('data.data.0.amount_minor', 12500);
    }

    public function test_super_admin_can_view_refund_register_without_executing_refunds(): void
    {
        $attempt = $this->attempt();
        $refund = PaymentRefundRequest::query()->create([
            'refund_number' => 'RF-TEST-0001',
            'order_id' => $attempt->order_id,
            'payment_attempt_id' => $attempt->id,
            'amount_minor' => 2500,
            'currency_code' => 'PKR',
            'status' => 'requested',
            'idempotency_key' => 'refund-test-1',
            'requested_at' => now(),
            'reason' => 'Customer request',
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/payment-operations/refunds?status=requested')
            ->assertOk()
            ->assertJsonPath('summary.requested', 1)
            ->assertJsonPath('data.data.0.id', $refund->id)
            ->assertJsonPath('data.data.0.amount_minor', 2500);
    }

    public function test_payment_operations_are_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/payment-operations/attempts')
            ->assertForbidden();
    }
}

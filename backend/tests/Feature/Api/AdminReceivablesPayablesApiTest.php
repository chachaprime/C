<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminReceivablesPayablesApiTest extends TestCase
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

    public function test_report_separates_unpaid_orders_and_approved_unpaid_expenses_by_currency(): void
    {
        $user = User::factory()->create();
        $now = now();
        DB::table('orders')->insert([
            'order_number' => 'CH-AR-USD-1', 'user_id' => $user->id,
            'status' => 'processing', 'payment_status' => 'unpaid',
            'payment_method' => 'cod', 'currency_code' => 'USD',
            'subtotal' => 125.50, 'shipping_total' => 0, 'tax_total' => 0,
            'grand_total' => 125.50, 'shipping_address' => json_encode(['city' => 'Test']),
            'created_at' => $now->copy()->subDays(45), 'updated_at' => $now,
        ]);
        DB::table('orders')->insert([
            'order_number' => 'CH-AR-PAID-1', 'user_id' => $user->id,
            'status' => 'delivered', 'payment_status' => 'paid',
            'payment_method' => 'card', 'currency_code' => 'USD',
            'subtotal' => 99.00, 'shipping_total' => 0, 'tax_total' => 0,
            'grand_total' => 99.00, 'shipping_address' => json_encode(['city' => 'Test']),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('operating_expenses')->insert([
            'category' => 'office_rent', 'description' => 'Office rent',
            'vendor_name' => 'Test landlord', 'reference' => 'RENT-USD-1',
            'amount_minor' => 50000, 'currency_code' => 'USD',
            'status' => 'approved', 'expense_date' => $now->copy()->subDays(70)->toDateString(),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('operating_expenses')->insert([
            'category' => 'marketing', 'description' => 'Already paid',
            'amount_minor' => 12000, 'currency_code' => 'USD',
            'status' => 'paid', 'expense_date' => $now->toDateString(),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/receivables-payables?currency_code=USD')
            ->assertOk()
            ->assertJsonPath('customer_unpaid_orders.total', 1)
            ->assertJsonPath('customer_unpaid_orders.data.0.amount_minor', 12550)
            ->assertJsonPath('customer_unpaid_orders.data.0.age_bucket', '31_60')
            ->assertJsonPath('approved_unpaid_expenses.data.0.amount_minor', 50000)
            ->assertJsonPath('approved_unpaid_expenses.data.0.age_bucket', '61_90')
            ->assertJsonPath('seller_wallet_payables.data', []);
    }

    public function test_non_admin_cannot_view_receivables_and_payables_report(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/receivables-payables')
            ->assertForbidden();
    }
}

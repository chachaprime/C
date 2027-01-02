<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\PaymentLedgerJournal;
use App\Models\Role;
use App\Models\SellerWalletAccount;
use App\Models\SellerWalletEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminFinanceDashboardApiTest extends TestCase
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

    public function test_dashboard_reports_orders_wallet_and_posted_ledger_by_currency(): void
    {
        $business = Business::query()->create([
            'name' => 'Finance Dashboard Seller',
            'slug' => 'finance-dashboard-seller',
            'business_type' => 'seller',
            'status' => 'active',
        ]);
        $wallet = SellerWalletAccount::query()->create([
            'business_id' => $business->id, 'currency_code' => 'PKR', 'status' => 'active',
        ]);
        SellerWalletEntry::query()->create([
            'wallet_account_id' => $wallet->id, 'business_id' => $business->id,
            'entry_type' => 'sale_proceeds', 'direction' => 'credit', 'amount_minor' => 7500,
            'currency_code' => 'PKR', 'source_type' => 'dashboard_test_credit', 'source_id' => 1,
            'description' => 'Test wallet credit', 'posted_at' => now(),
        ]);

        $journal = PaymentLedgerJournal::query()->create([
            'journal_number' => 'CH-DASHBOARD-TEST-1',
            'source_type' => 'dashboard_test', 'source_id' => 1,
            'currency_code' => 'PKR', 'effective_at' => now(), 'recorded_at' => now(),
            'status' => 'posted',
        ]);
        $journal->postings()->createMany([
            ['account_code' => 'customer_funds_payable', 'direction' => 'debit', 'amount_minor' => 10000, 'currency_code' => 'PKR', 'created_at' => now()],
            ['account_code' => 'marketplace_commission_revenue', 'direction' => 'credit', 'amount_minor' => 2500, 'currency_code' => 'PKR', 'created_at' => now()],
            ['account_code' => 'seller_wallet_payable', 'direction' => 'credit', 'amount_minor' => 7500, 'currency_code' => 'PKR', 'created_at' => now()],
        ]);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/finance/dashboard');

        $response->assertOk()
            ->assertJsonPath('ledger_by_currency.0.currency_code', 'PKR')
            ->assertJsonPath('ledger_by_currency.0.commission_revenue_minor', 2500)
            ->assertJsonPath('ledger_by_currency.0.seller_wallet_payable_net_minor', 7500)
            ->assertJsonPath('wallet_balances_by_currency.0.seller_wallet_balance_minor', 7500);
    }

    public function test_non_admin_cannot_access_finance_dashboard(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/finance/dashboard')
            ->assertForbidden();
    }
}

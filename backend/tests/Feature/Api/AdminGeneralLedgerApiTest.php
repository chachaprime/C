<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminGeneralLedgerApiTest extends TestCase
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

    public function test_super_admin_can_view_balances_separated_by_currency_and_balanced_journals(): void
    {
        $now = now();
        $journalId = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-GL-TEST-1',
            'source_type' => 'test_collection',
            'source_id' => 1001,
            'currency_code' => 'PKR',
            'effective_at' => $now,
            'recorded_at' => $now,
            'status' => 'posted',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert([
            ['journal_id' => $journalId, 'account_code' => 'payment_gateway_clearing', 'direction' => 'debit', 'amount_minor' => 12500, 'currency_code' => 'PKR', 'created_at' => $now],
            ['journal_id' => $journalId, 'account_code' => 'customer_funds_payable', 'direction' => 'credit', 'amount_minor' => 12500, 'currency_code' => 'PKR', 'created_at' => $now],
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/general-ledger?currency_code=PKR')
            ->assertOk()
            ->assertJsonPath('balances.0.currency_code', 'PKR')
            ->assertJsonPath('totals_by_currency.0.debit_total_minor', 12500)
            ->assertJsonPath('totals_by_currency.0.credit_total_minor', 12500)
            ->assertJsonPath('journals.data.0.balanced', true);

        $this->assertDatabaseHas('payment_ledger_accounts', [
            'account_code' => 'payment_gateway_clearing',
            'account_type' => 'asset',
        ]);
    }

    public function test_account_code_filter_limits_journal_register_to_journals_posting_to_that_account(): void
    {
        $now = now();
        $matchingId = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-GL-ACCOUNT-1',
            'source_type' => 'test_account_filter',
            'source_id' => 2001,
            'currency_code' => 'PKR',
            'effective_at' => $now,
            'recorded_at' => $now,
            'status' => 'posted',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $otherId = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-GL-ACCOUNT-2',
            'source_type' => 'test_account_filter',
            'source_id' => 2002,
            'currency_code' => 'PKR',
            'effective_at' => $now,
            'recorded_at' => $now,
            'status' => 'posted',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert([
            ['journal_id' => $matchingId, 'account_code' => 'payment_gateway_clearing', 'direction' => 'debit', 'amount_minor' => 5000, 'currency_code' => 'PKR', 'created_at' => $now],
            ['journal_id' => $matchingId, 'account_code' => 'customer_funds_payable', 'direction' => 'credit', 'amount_minor' => 5000, 'currency_code' => 'PKR', 'created_at' => $now],
            ['journal_id' => $otherId, 'account_code' => 'customer_funds_payable', 'direction' => 'debit', 'amount_minor' => 7000, 'currency_code' => 'PKR', 'created_at' => $now],
            ['journal_id' => $otherId, 'account_code' => 'marketplace_commission_revenue', 'direction' => 'credit', 'amount_minor' => 7000, 'currency_code' => 'PKR', 'created_at' => $now],
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/general-ledger?account_code=payment_gateway_clearing')
            ->assertOk()
            ->assertJsonCount(1, 'journals.data')
            ->assertJsonPath('journals.data.0.id', $matchingId)
            ->assertJsonPath('journals.data.0.debit_total_minor', 5000)
            ->assertJsonPath('journals.data.0.credit_total_minor', 5000)
            ->assertJsonPath('journals.data.0.balanced', true)
            ->assertJsonPath('totals_by_currency.0.debit_total_minor', 5000)
            ->assertJsonPath('totals_by_currency.0.credit_total_minor', 0);
    }

    public function test_journal_with_postings_in_a_different_currency_is_flagged_for_review(): void
    {
        $now = now();
        $journalId = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-GL-CURRENCY-MISMATCH',
            'source_type' => 'test_currency_mismatch',
            'source_id' => 3001,
            'currency_code' => 'USD',
            'effective_at' => $now,
            'recorded_at' => $now,
            'status' => 'posted',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert([
            ['journal_id' => $journalId, 'account_code' => 'payment_gateway_clearing', 'direction' => 'debit', 'amount_minor' => 5000, 'currency_code' => 'EUR', 'created_at' => $now],
            ['journal_id' => $journalId, 'account_code' => 'customer_funds_payable', 'direction' => 'credit', 'amount_minor' => 5000, 'currency_code' => 'USD', 'created_at' => $now],
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/general-ledger?currency_code=USD')
            ->assertOk()
            ->assertJsonPath('journals.data.0.id', $journalId)
            ->assertJsonPath('journals.data.0.currency_mismatch_count', 1)
            ->assertJsonPath('journals.data.0.balanced', false);
    }

    public function test_non_admin_cannot_view_general_ledger(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/general-ledger')
            ->assertForbidden();
    }
}

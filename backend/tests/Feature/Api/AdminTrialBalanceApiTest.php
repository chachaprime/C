<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminTrialBalanceApiTest extends TestCase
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

    private function journal(string $number, string $date, array $postings, string $currency = 'USD'): void
    {
        $now = now();
        $id = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => $number,
            'source_type' => 'trial_balance_test',
            'source_id' => random_int(10000, 99999),
            'currency_code' => $currency,
            'effective_at' => $date,
            'recorded_at' => $now,
            'status' => 'posted',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert(array_map(
            fn (array $line): array => [
                'journal_id' => $id,
                'account_code' => $line[0],
                'direction' => $line[1],
                'amount_minor' => $line[2],
                'currency_code' => $currency,
                'created_at' => $now,
            ],
            $postings,
        ));
    }

    public function test_trial_balance_and_balance_sheet_are_balanced_by_currency_as_of_date(): void
    {
        $this->journal('CH-TB-OPEN', '2026-12-01', [
            ['bank_cash', 'debit', 10000],
            ['customer_funds_payable', 'credit', 10000],
        ]);
        $this->journal('CH-TB-REVENUE', '2026-12-10', [
            ['customer_funds_payable', 'debit', 4000],
            ['marketplace_commission_revenue', 'credit', 4000],
        ]);
        $this->journal('CH-TB-FUTURE', '2027-01-01', [
            ['bank_cash', 'debit', 9000],
            ['customer_funds_payable', 'credit', 9000],
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/trial-balance?currency_code=USD&as_of=2026-12-31')
            ->assertOk()
            ->assertJsonPath('as_of', '2026-12-31')
            ->assertJsonPath('trial_balance.totals_by_currency.0.currency_code', 'USD')
            ->assertJsonPath('trial_balance.totals_by_currency.0.debit_minor', 10000)
            ->assertJsonPath('trial_balance.totals_by_currency.0.credit_minor', 10000)
            ->assertJsonPath('trial_balance.totals_by_currency.0.difference_minor', 0)
            ->assertJsonPath('balance_sheet.0.assets_minor', 10000)
            ->assertJsonPath('balance_sheet.0.liabilities_minor', 6000)
            ->assertJsonPath('balance_sheet.0.current_earnings_minor', 4000)
            ->assertJsonPath('balance_sheet.0.liabilities_and_equity_minor', 10000)
            ->assertJsonPath('balance_sheet.0.balanced', true);
    }

 
    public function test_unmapped_only_currency_is_present_and_marked_unbalanced_in_reports(): void
    {
        $this->journal('CH-TB-UNMAPPED-EUR', '2026-12-15', [
            ['unmapped_eur_asset', 'debit', 1500],
            ['unmapped_eur_equity', 'credit', 1500],
        ], 'EUR');

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/trial-balance?as_of=2026-12-31')
            ->assertOk()
            ->assertJsonPath('trial_balance.totals_by_currency.0.currency_code', 'EUR')
            ->assertJsonPath('trial_balance.totals_by_currency.0.debit_minor', 0)
            ->assertJsonPath('trial_balance.totals_by_currency.0.credit_minor', 0)
            ->assertJsonPath('trial_balance.totals_by_currency.0.unmapped_posting_count', 2)
            ->assertJsonPath('trial_balance.totals_by_currency.0.balanced', false)
            ->assertJsonPath('balance_sheet.0.currency_code', 'EUR')
            ->assertJsonPath('balance_sheet.0.unmapped_posting_count', 2)
            ->assertJsonPath('balance_sheet.0.balanced', false);
    }

    public function test_mixed_currency_journal_marks_both_currencies_unbalanced(): void
    {
        $now = now();
        $journalId = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-TB-CURRENCY-MISMATCH',
            'source_type' => 'trial_balance_currency_mismatch',
            'source_id' => 4001,
            'currency_code' => 'USD',
            'effective_at' => '2026-12-20',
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
            ->getJson('/api/v1/admin/access/trial-balance?as_of=2026-12-31')
            ->assertOk()
            ->assertJsonPath('currency_mismatches.0.currency_code', 'EUR')
            ->assertJsonPath('currency_mismatches.0.posting_count', 1)
            ->assertJsonPath('currency_mismatches.1.currency_code', 'USD')
            ->assertJsonPath('currency_mismatches.1.posting_count', 1)
            ->assertJsonPath('trial_balance.totals_by_currency.0.currency_mismatch_posting_count', 1)
            ->assertJsonPath('trial_balance.totals_by_currency.0.balanced', false)
            ->assertJsonPath('trial_balance.totals_by_currency.1.currency_mismatch_posting_count', 1)
            ->assertJsonPath('trial_balance.totals_by_currency.1.balanced', false)
            ->assertJsonPath('balance_sheet.0.balanced', false)
            ->assertJsonPath('balance_sheet.1.balanced', false);
    }

    public function test_non_admin_cannot_view_trial_balance(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/trial-balance')
            ->assertForbidden();
    }
}

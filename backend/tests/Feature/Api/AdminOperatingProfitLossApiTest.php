<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminOperatingProfitLossApiTest extends TestCase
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

    public function test_management_statement_uses_posted_commission_and_approved_expenses_by_currency(): void
    {
        $now = now();
        $journal = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-PL-TEST-1', 'source_type' => 'test_commission',
            'source_id' => 7001, 'currency_code' => 'USD', 'effective_at' => $now,
            'recorded_at' => $now, 'status' => 'posted', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert([
            ['journal_id' => $journal, 'account_code' => 'marketplace_commission_revenue', 'direction' => 'credit', 'amount_minor' => 25000, 'currency_code' => 'USD', 'created_at' => $now],
        ]);
        $expenseId = DB::table('operating_expenses')->insertGetId([
            'category' => 'office_rent', 'description' => 'Office rent', 'amount_minor' => 8000, 'currency_code' => 'USD', 'status' => 'approved', 'expense_date' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('operating_expenses')->insert([
            ['category' => 'marketing', 'description' => 'Pending campaign', 'amount_minor' => 4000, 'currency_code' => 'USD', 'status' => 'pending_review', 'expense_date' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now],
            ['category' => 'logistics', 'description' => 'China shipping', 'amount_minor' => 3000, 'currency_code' => 'PKR', 'status' => 'paid', 'expense_date' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now],
        ]);
        $expenseJournal = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-EXP-'.$expenseId, 'source_type' => 'operating_expense_approval',
            'source_id' => $expenseId, 'currency_code' => 'USD', 'effective_at' => $now,
            'recorded_at' => $now, 'status' => 'posted', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert([
            ['journal_id' => $expenseJournal, 'account_code' => 'operating_expense_office_rent', 'direction' => 'debit', 'amount_minor' => 8000, 'currency_code' => 'USD', 'created_at' => $now],
            ['journal_id' => $expenseJournal, 'account_code' => 'operating_expenses_payable', 'direction' => 'credit', 'amount_minor' => 8000, 'currency_code' => 'USD', 'created_at' => $now],
        ]);

        $paidExpenseId = DB::table('operating_expenses')->insertGetId([
            'category' => 'software', 'description' => 'Paid annual software', 'amount_minor' => 3000,
            'currency_code' => 'USD', 'status' => 'paid', 'expense_date' => $now->toDateString(),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $paidApprovalJournal = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-EXP-'.$paidExpenseId, 'source_type' => 'operating_expense_approval',
            'source_id' => $paidExpenseId, 'currency_code' => 'USD', 'effective_at' => $now,
            'recorded_at' => $now, 'status' => 'posted', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert([
            ['journal_id' => $paidApprovalJournal, 'account_code' => 'operating_expense_software', 'direction' => 'debit', 'amount_minor' => 3000, 'currency_code' => 'USD', 'created_at' => $now],
            ['journal_id' => $paidApprovalJournal, 'account_code' => 'operating_expenses_payable', 'direction' => 'credit', 'amount_minor' => 3000, 'currency_code' => 'USD', 'created_at' => $now],
        ]);
        $paymentJournal = DB::table('payment_ledger_journals')->insertGetId([
            'journal_number' => 'CH-EXPPAY-TEST-'.$paidExpenseId, 'source_type' => 'operating_expense_bank_payment',
            'source_id' => $paidExpenseId, 'currency_code' => 'USD', 'effective_at' => $now,
            'recorded_at' => $now, 'status' => 'posted', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('payment_ledger_postings')->insert([
            ['journal_id' => $paymentJournal, 'account_code' => 'operating_expenses_payable', 'direction' => 'debit', 'amount_minor' => 3000, 'currency_code' => 'USD', 'created_at' => $now],
            ['journal_id' => $paymentJournal, 'account_code' => 'bank_cash', 'direction' => 'credit', 'amount_minor' => 3000, 'currency_code' => 'USD', 'created_at' => $now],
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/admin/access/operating-profit-loss?currency_code=USD')
            ->assertOk()
            ->assertJsonPath('statements.0.currency_code', 'USD')
            ->assertJsonPath('statements.0.posted_commission_revenue_minor', 25000)
            ->assertJsonPath('statements.0.posted_operating_expense_minor', 11000)
            ->assertJsonPath('statements.0.management_contribution_minor', 14000)
            ->assertJsonPath('statements.0.approved_unpaid_expense_minor', 8000)
            ->assertJsonPath('statements.0.paid_expense_evidence_minor', 3000);
    }

    public function test_non_admin_cannot_view_operating_profit_loss(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/access/operating-profit-loss')
            ->assertForbidden();
    }
}

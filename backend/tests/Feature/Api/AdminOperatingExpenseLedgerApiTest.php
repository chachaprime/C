<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminOperatingExpenseLedgerApiTest extends TestCase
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

    public function test_approval_posts_balanced_expense_and_payable_journal_once(): void
    {
        $submitter = $this->admin();
        $reviewer = $this->admin();

        $created = $this->actingAs($submitter, 'sanctum')
            ->postJson('/api/v1/admin/access/operating-expenses', [
                'category' => 'office_rent',
                'description' => 'Monthly office rent',
                'vendor_name' => 'Property owner',
                'amount_minor' => 125000,
                'currency_code' => 'PKR',
                'expense_date' => now()->toDateString(),
            ])->assertCreated();

        $expenseId = $created->json('expense.id');

        $this->actingAs($reviewer, 'sanctum')
            ->postJson('/api/v1/admin/access/operating-expenses/'.$expenseId.'/review', [
                'decision' => 'approved',
                'note' => 'Invoice and amount checked.',
            ])->assertOk();

        $this->assertDatabaseHas('payment_ledger_journals', [
            'source_type' => 'operating_expense_approval',
            'source_id' => $expenseId,
            'journal_number' => 'CH-EXP-'.$expenseId,
            'status' => 'posted',
            'currency_code' => 'PKR',
        ]);

        $journalId = DB::table('payment_ledger_journals')
            ->where('source_type', 'operating_expense_approval')
            ->where('source_id', $expenseId)->value('id');

        $this->assertDatabaseHas('payment_ledger_postings', [
            'journal_id' => $journalId,
            'account_code' => 'operating_expense_office_rent',
            'direction' => 'debit',
            'amount_minor' => 125000,
            'currency_code' => 'PKR',
        ]);
        $this->assertDatabaseHas('payment_ledger_postings', [
            'journal_id' => $journalId,
            'account_code' => 'operating_expenses_payable',
            'direction' => 'credit',
            'amount_minor' => 125000,
            'currency_code' => 'PKR',
        ]);

        $totals = DB::table('payment_ledger_postings')->where('journal_id', $journalId)
            ->selectRaw("SUM(CASE WHEN direction = 'debit' THEN amount_minor ELSE 0 END) as debits")
            ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE 0 END) as credits")
            ->first();
        $this->assertSame(125000, (int) $totals->debits);
        $this->assertSame(125000, (int) $totals->credits);
        $this->assertSame(1, DB::table('payment_ledger_journals')
            ->where('source_type', 'operating_expense_approval')->where('source_id', $expenseId)->count());
    }

    public function test_rejected_expense_does_not_post_a_journal(): void
    {
        $submitter = $this->admin();
        $reviewer = $this->admin();

        $created = $this->actingAs($submitter, 'sanctum')
            ->postJson('/api/v1/admin/access/operating-expenses', [
                'category' => 'marketing',
                'description' => 'Campaign proposal',
                'amount_minor' => 5000,
                'currency_code' => 'USD',
                'expense_date' => now()->toDateString(),
            ])->assertCreated();

        $expenseId = $created->json('expense.id');
        $this->actingAs($reviewer, 'sanctum')
            ->postJson('/api/v1/admin/access/operating-expenses/'.$expenseId.'/review', [
                'decision' => 'rejected',
                'note' => 'Supporting documents are incomplete.',
            ])->assertOk();

        $this->assertDatabaseMissing('payment_ledger_journals', [
            'source_type' => 'operating_expense_approval',
            'source_id' => $expenseId,
        ]);
    }

    public function test_submitter_cannot_approve_own_expense_and_no_journal_is_created(): void
    {
        $submitter = $this->admin();
        $created = $this->actingAs($submitter, 'sanctum')
            ->postJson('/api/v1/admin/access/operating-expenses', [
                'category' => 'software',
                'description' => 'Annual software subscription',
                'amount_minor' => 9900,
                'currency_code' => 'USD',
                'expense_date' => now()->toDateString(),
            ])->assertCreated();

        $expenseId = $created->json('expense.id');
        $this->actingAs($submitter, 'sanctum')
            ->postJson('/api/v1/admin/access/operating-expenses/'.$expenseId.'/review', [
                'decision' => 'approved',
                'note' => 'I approve this expense.',
            ])->assertForbidden();

        $this->assertDatabaseMissing('payment_ledger_journals', [
            'source_type' => 'operating_expense_approval',
            'source_id' => $expenseId,
        ]);
    }
}

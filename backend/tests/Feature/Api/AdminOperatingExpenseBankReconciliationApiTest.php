<?php

namespace Tests\Feature\Api;

use App\Models\OperatingExpense;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminOperatingExpenseBankReconciliationApiTest extends TestCase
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

    private function expense(string $reference = 'RENT-INV-2026-12', int $amount = 25000): OperatingExpense
    {
        return OperatingExpense::query()->create([
            'category' => 'office_rent',
            'description' => 'Monthly office rent',
            'vendor_name' => 'Property owner',
            'amount_minor' => $amount,
            'currency_code' => 'PKR',
            'reference' => $reference,
            'status' => 'approved',
            'expense_date' => now()->toDateString(),
        ]);
    }

    public function test_exact_bank_debit_match_posts_payable_clearance_and_marks_expense_paid(): void
    {
        $expense = $this->expense();
        $this->actingAs($this->admin(), 'sanctum')
            ->post('/api/v1/admin/access/operating-expenses/bank-payments/import', [
                'bank_account_ref' => 'PK-OPERATING-001',
                'statement' => UploadedFile::fake()->createWithContent(
                    'expense-debits.csv',
                    "bank_transaction_reference,expense_reference,debit_amount_minor,currency_code,value_date\n"
                    ."BANK-DEBIT-001,RENT-INV-2026-12,25000,PKR,2026-12-29\n"
                ),
            ])->assertCreated()
            ->assertJsonPath('matched_count', 1)
            ->assertJsonPath('review_count', 0);

        $this->assertDatabaseHas('operating_expenses', [
            'id' => $expense->id,
            'status' => 'paid',
            'payment_reference' => 'BANK-DEBIT-001',
        ]);
        $this->assertDatabaseHas('operating_expense_bank_matches', [
            'bank_transaction_reference' => 'BANK-DEBIT-001',
            'expense_id' => $expense->id,
            'match_status' => 'matched',
        ]);

        $journal = DB::table('payment_ledger_journals')
            ->where('source_type', 'operating_expense_bank_payment')->first();
        $this->assertNotNull($journal);
        $this->assertDatabaseHas('payment_ledger_postings', [
            'journal_id' => $journal->id,
            'account_code' => 'operating_expenses_payable',
            'direction' => 'debit',
            'amount_minor' => 25000,
            'currency_code' => 'PKR',
        ]);
        $this->assertDatabaseHas('payment_ledger_postings', [
            'journal_id' => $journal->id,
            'account_code' => 'bank_cash',
            'direction' => 'credit',
            'amount_minor' => 25000,
            'currency_code' => 'PKR',
        ]);
    }

    public function test_amount_mismatch_is_held_for_review_without_payment_or_journal(): void
    {
        $expense = $this->expense('RENT-INV-2026-12-MISMATCH', 25000);
        $this->actingAs($this->admin(), 'sanctum')
            ->post('/api/v1/admin/access/operating-expenses/bank-payments/import', [
                'bank_account_ref' => 'PK-OPERATING-002',
                'statement' => UploadedFile::fake()->createWithContent(
                    'expense-debits-mismatch.csv',
                    "bank_transaction_reference,expense_reference,debit_amount_minor,currency_code,value_date\n"
                    ."BANK-DEBIT-MISMATCH,RENT-INV-2026-12-MISMATCH,24999,PKR,2026-12-29\n"
                ),
            ])->assertCreated()
            ->assertJsonPath('matched_count', 0)
            ->assertJsonPath('review_count', 1);

        $this->assertDatabaseHas('operating_expenses', ['id' => $expense->id, 'status' => 'approved']);
        $this->assertDatabaseHas('operating_expense_bank_matches', [
            'bank_transaction_reference' => 'BANK-DEBIT-MISMATCH',
            'match_status' => 'review_required',
        ]);
        $this->assertDatabaseMissing('payment_ledger_journals', [
            'source_type' => 'operating_expense_bank_payment',
        ]);
    }

    public function test_exact_expense_bank_statement_file_cannot_be_imported_twice(): void
    {
        $this->actingAs($this->admin(), 'sanctum');
        $csv = "bank_transaction_reference,expense_reference,debit_amount_minor,currency_code,value_date\n"
            ."BANK-DUPLICATE,NO-MATCH-REF,1000,PKR,2026-12-29\n";
        $payload = ['bank_account_ref' => 'PK-OPERATING-DUP'];
        $this->post('/api/v1/admin/access/operating-expenses/bank-payments/import', [
            ...$payload, 'statement' => UploadedFile::fake()->createWithContent('debits.csv', $csv),
        ])->assertCreated();
        $this->post('/api/v1/admin/access/operating-expenses/bank-payments/import', [
            ...$payload, 'statement' => UploadedFile::fake()->createWithContent('debits.csv', $csv),
        ])->assertStatus(409);
    }
    public function test_a_second_distinct_bank_transaction_cannot_pay_the_same_expense_twice(): void
    {
        $expense = $this->expense('RENT-INV-ONE-PAYMENT', 25000);
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum');

        $firstCsv = "bank_transaction_reference,expense_reference,debit_amount_minor,currency_code,value_date\n"
            ."BANK-EXPENSE-FIRST,RENT-INV-ONE-PAYMENT,25000,PKR,2026-12-29\n";
        $this->post('/api/v1/admin/access/operating-expenses/bank-payments/import', [
            'bank_account_ref' => 'PK-OPERATING-ONE',
            'statement' => UploadedFile::fake()->createWithContent('first-payment.csv', $firstCsv),
        ])->assertCreated()->assertJsonPath('matched_count', 1);

        $secondCsv = "bank_transaction_reference,expense_reference,debit_amount_minor,currency_code,value_date\n"
            ."BANK-EXPENSE-SECOND,RENT-INV-ONE-PAYMENT,25000,PKR,2026-12-30\n";
        $this->post('/api/v1/admin/access/operating-expenses/bank-payments/import', [
            'bank_account_ref' => 'PK-OPERATING-ONE',
            'statement' => UploadedFile::fake()->createWithContent('second-payment.csv', $secondCsv),
        ])->assertCreated()->assertJsonPath('matched_count', 0)->assertJsonPath('review_count', 1);

        $this->assertDatabaseHas('operating_expenses', ['id' => $expense->id, 'status' => 'paid']);
        $this->assertSame(1, DB::table('payment_ledger_journals')
            ->where('source_type', 'operating_expense_bank_payment')->count());
        $this->assertDatabaseHas('operating_expense_bank_matches', [
            'bank_transaction_reference' => 'BANK-EXPENSE-SECOND',
            'expense_id' => null,
            'match_status' => 'review_required',
        ]);
    }

}

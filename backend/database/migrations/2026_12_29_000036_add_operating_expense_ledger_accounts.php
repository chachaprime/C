<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $accounts = [
            ['operating_expenses_payable', 'Operating expenses payable', 'liability', 'credit', 'Approved operating expenses awaiting verified payment.'],
            ['operating_expense_payment_gateway_fee', 'Payment gateway fee expense', 'expense', 'debit', 'Recognised payment gateway fees. Do not duplicate provider settlement fees.'],
            ['operating_expense_bank_charge', 'Bank charge expense', 'expense', 'debit', 'Bank and transfer charges.'],
            ['operating_expense_logistics', 'Logistics expense', 'expense', 'debit', 'Marketplace logistics and delivery operating costs.'],
            ['operating_expense_salary', 'Staff salary expense', 'expense', 'debit', 'Staff salary and compensation expense.'],
            ['operating_expense_office_rent', 'Office rent expense', 'expense', 'debit', 'Office and premises rent.'],
            ['operating_expense_marketing', 'Marketing expense', 'expense', 'debit', 'Marketing and advertising expense.'],
            ['operating_expense_software', 'Software expense', 'expense', 'debit', 'Software and technology subscriptions.'],
            ['operating_expense_other', 'Other operating expense', 'expense', 'debit', 'Other approved operating expenses.'],
        ];

        foreach ($accounts as [$code, $name, $type, $normal, $description]) {
            DB::table('payment_ledger_accounts')->updateOrInsert(
                ['account_code' => $code],
                ['account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal, 'description' => $description, 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            );
        }
    }

    public function down(): void
    {
        DB::table('payment_ledger_accounts')->whereIn('account_code', [
            'operating_expenses_payable',
            'operating_expense_payment_gateway_fee',
            'operating_expense_bank_charge',
            'operating_expense_logistics',
            'operating_expense_salary',
            'operating_expense_office_rent',
            'operating_expense_marketing',
            'operating_expense_software',
            'operating_expense_other',
        ])->delete();
    }
};

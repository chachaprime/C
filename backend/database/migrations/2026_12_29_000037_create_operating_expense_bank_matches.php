<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operating_expense_bank_matches', function (Blueprint $table): void {
            $table->id();
            $table->string('bank_account_ref', 128);
            $table->string('bank_transaction_reference', 191);
            $table->char('statement_file_sha256', 64);
            $table->foreignId('expense_id')->nullable()->constrained('operating_expenses')->restrictOnDelete();
            $table->unsignedBigInteger('debit_amount_minor');
            $table->char('currency_code', 3);
            $table->date('value_date')->nullable();
            $table->string('match_status', 32);
            $table->json('issues')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('matched_at')->nullable();
            $table->timestamps();
            $table->unique(['bank_account_ref', 'bank_transaction_reference'], 'expense_bank_txn_unique');
            $table->index(['expense_id', 'match_status']);
            $table->index(['statement_file_sha256']);
        });

        $now = now();
        DB::table('payment_ledger_accounts')->updateOrInsert(
            ['account_code' => 'bank_cash'],
            ['account_name' => 'Bank cash', 'account_type' => 'asset', 'normal_balance' => 'debit', 'description' => 'Bank account balances supported by matched bank statement debits and credits.', 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('operating_expense_bank_matches');
        DB::table('payment_ledger_accounts')->where('account_code', 'bank_cash')->delete();
    }
};

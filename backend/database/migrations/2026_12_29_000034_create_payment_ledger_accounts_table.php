<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_ledger_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('account_code', 64)->unique();
            $table->string('account_name', 120);
            $table->string('account_type', 24);
            $table->string('normal_balance', 6);
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('payment_ledger_accounts')->insert([
            ['account_code' => 'payment_gateway_clearing', 'account_name' => 'Payment gateway clearing', 'account_type' => 'asset', 'normal_balance' => 'debit', 'description' => 'Amounts due from payment providers before bank settlement.', 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['account_code' => 'customer_funds_payable', 'account_name' => 'Customer funds payable', 'account_type' => 'liability', 'normal_balance' => 'credit', 'description' => 'Customer collections held pending allocation and settlement.', 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['account_code' => 'seller_wallet_payable', 'account_name' => 'Seller wallet payable', 'account_type' => 'liability', 'normal_balance' => 'credit', 'description' => 'Net amounts owed to sellers through their wallet balances.', 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['account_code' => 'marketplace_commission_revenue', 'account_name' => 'Marketplace commission revenue', 'account_type' => 'revenue', 'normal_balance' => 'credit', 'description' => 'Commission revenue recognized through posted commission journals.', 'is_system' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_ledger_accounts');
    }
};

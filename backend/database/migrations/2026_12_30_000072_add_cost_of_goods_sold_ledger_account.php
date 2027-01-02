<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('payment_ledger_accounts')->updateOrInsert(
            ['account_code' => 'cost_of_goods_sold'],
            [
                'account_name' => 'Cost of goods sold',
                'account_type' => 'expense',
                'normal_balance' => 'debit',
                'description' => 'FIFO inventory cost recognized when distributor warehouse stock is dispatched.',
                'is_system' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('payment_ledger_accounts')
            ->where('account_code', 'cost_of_goods_sold')
            ->delete();
    }
};

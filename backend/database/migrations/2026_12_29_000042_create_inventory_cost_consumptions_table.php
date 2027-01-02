<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_cost_consumptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_movement_id')->constrained('warehouse_movements')->restrictOnDelete();
            $table->foreignId('inventory_cost_layer_id')->constrained('inventory_cost_layers')->restrictOnDelete();
            $table->unsignedInteger('quantity_consumed');
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unsignedBigInteger('total_cost_minor');
            $table->char('currency_code', 3);
            $table->timestamp('consumed_at');
            $table->timestamps();
            $table->unique(['warehouse_movement_id', 'inventory_cost_layer_id'], 'inventory_cost_consumption_unique');
            $table->index(['currency_code', 'consumed_at']);
        });

        DB::table('payment_ledger_accounts')->updateOrInsert(
            ['account_code' => 'cost_of_goods_sold'],
            ['account_name' => 'Cost of goods sold', 'account_type' => 'expense', 'normal_balance' => 'debit', 'description' => 'Cost recognized when costed warehouse inventory is dispatched.', 'is_system' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_cost_consumptions');
        DB::table('payment_ledger_accounts')->where('account_code', 'cost_of_goods_sold')->delete();
    }
};

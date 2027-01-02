<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('production_work_orders', function (Blueprint $table): void {
            $table->unsignedInteger('warehouse_received_quantity')->default(0)->after('completed_quantity');
            $table->index(['business_id', 'status', 'warehouse_received_quantity'], 'production_warehouse_receipt_idx');
        });
    }

    public function down(): void
    {
        Schema::table('production_work_orders', function (Blueprint $table): void {
            $table->dropIndex('production_warehouse_receipt_idx');
            $table->dropColumn('warehouse_received_quantity');
        });
    }
};

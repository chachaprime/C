<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->foreignId('franchise_branch_id')->nullable()->after('business_id')
                ->constrained('franchise_branches')->restrictOnDelete();
            $table->foreignId('fulfillment_warehouse_id')->nullable()->after('franchise_branch_id')
                ->constrained('warehouses')->restrictOnDelete();
            $table->index(['franchise_branch_id', 'fulfillment_status', 'fulfilled_at'], 'order_items_franchise_sales_lookup');
        });

        Schema::table('franchise_royalty_declarations', function (Blueprint $table): void {
            $table->string('sales_source', 24)->default('self_reported')->after('gross_sales_minor');
            $table->unsignedInteger('verified_order_count')->default(0)->after('sales_source');
            $table->timestamp('sales_calculated_at')->nullable()->after('verified_order_count');
        });
    }

    public function down(): void
    {
        Schema::table('franchise_royalty_declarations', function (Blueprint $table): void {
            $table->dropColumn(['sales_source', 'verified_order_count', 'sales_calculated_at']);
        });
        if (DB::connection()->getDriverName() === 'mysql') {
            Schema::table('order_items', function (Blueprint $table): void {
                // Keep the franchise_branch_id FK indexed while removing its composite lookup.
                $table->index('franchise_branch_id', 'order_items_franchise_branch_fk_idx');
                $table->dropIndex('order_items_franchise_sales_lookup');
                $table->dropForeign('order_items_franchise_branch_id_foreign');
                $table->dropIndex('order_items_franchise_branch_fk_idx');
                $table->dropColumn('franchise_branch_id');
                $table->dropConstrainedForeignId('fulfillment_warehouse_id');
            });
        } else {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->dropIndex('order_items_franchise_sales_lookup');
                $table->dropConstrainedForeignId('fulfillment_warehouse_id');
                $table->dropConstrainedForeignId('franchise_branch_id');
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_stock_batches', function (Blueprint $table): void {
            $table->foreignId('product_variant_id')
                ->nullable()
                ->after('product_id')
                ->constrained('product_variants')
                ->nullOnDelete();
            $table->index(['warehouse_id', 'product_variant_id', 'expiry_date', 'received_at'], 'warehouse_variant_batch_fifo_idx');
        });

        Schema::table('warehouse_stock_audit_items', function (Blueprint $table): void {
            // Keep a standalone index for the audit_id foreign key before replacing
            // the composite unique index; MySQL will not drop an index used by an FK.
            $table->index('audit_id', 'warehouse_audit_items_audit_fk_idx');
            $table->dropUnique(['audit_id', 'product_id']);
            $table->foreignId('product_variant_id')
                ->nullable()
                ->after('product_id')
                ->constrained('product_variants')
                ->nullOnDelete();
            $table->string('inventory_key', 40)->nullable()->after('product_variant_id');
        });

        DB::table('warehouse_stock_audit_items')->orderBy('id')->get()->each(function ($item): void {
            DB::table('warehouse_stock_audit_items')->where('id', $item->id)
                ->update(['inventory_key' => 'product:'.$item->product_id]);
        });

        Schema::table('warehouse_stock_audit_items', function (Blueprint $table): void {
            $table->string('inventory_key', 40)->nullable(false)->change();
            $table->unique(['audit_id', 'inventory_key'], 'warehouse_audit_inventory_key_unique');
            $table->index(['audit_id', 'product_variant_id'], 'warehouse_audit_variant_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_stock_audit_items', function (Blueprint $table): void {
            $table->dropIndex('warehouse_audit_variant_lookup');
            $table->dropUnique('warehouse_audit_inventory_key_unique');
            $table->dropColumn('inventory_key');
            $table->dropConstrainedForeignId('product_variant_id');
            $table->unique(['audit_id', 'product_id']);
            $table->dropIndex('warehouse_audit_items_audit_fk_idx');
        });

        Schema::table('warehouse_stock_batches', function (Blueprint $table): void {
            $table->dropIndex('warehouse_variant_batch_fifo_idx');
            $table->dropConstrainedForeignId('product_variant_id');
        });
    }
};

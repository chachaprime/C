<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_cost_layers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            $table->foreignId('supplier_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_invoice_item_id')->constrained()->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->unsignedInteger('quantity_received');
            $table->unsignedInteger('quantity_remaining');
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unsignedBigInteger('remaining_value_minor');
            $table->timestamp('received_at');
            $table->timestamps();
            $table->unique('supplier_invoice_item_id');
            $table->index(['business_id', 'warehouse_id', 'currency_code'], 'icl_biz_wh_currency_idx');
            $table->index(['product_id', 'product_variant_id', 'received_at'], 'icl_product_variant_received_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_cost_layers');
    }
};

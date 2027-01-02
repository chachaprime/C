<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_purchase_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('return_number', 80)->unique();
            $table->string('supplier_credit_note_number', 120)->nullable();
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->string('status', 20)->default('pending_review');
            $table->text('reason');
            $table->text('review_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status', 'created_at']);
            $table->index(['purchase_order_id', 'status']);
        });

        Schema::create('supplier_purchase_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_purchase_return_id')->constrained(table: 'supplier_purchase_returns', indexName: 'spr_items_return_fk')->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained('purchase_order_items')->restrictOnDelete();
            $table->unsignedInteger('quantity_returned');
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unsignedBigInteger('line_total_minor');
            $table->string('batch_number', 100)->nullable();
            $table->timestamps();
            $table->index(['purchase_order_item_id', 'created_at'], 'spr_items_po_item_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_purchase_return_items');
        Schema::dropIfExists('supplier_purchase_returns');
    }
};

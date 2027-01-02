<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distributor_retailer_payment_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('distributor_business_id')->constrained(table: 'businesses', indexName: 'drpr_business_fk')->restrictOnDelete();
            $table->foreignId('retailer_link_id')->constrained('distributor_retailers')->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('payment_channel', 24);
            $table->string('payment_reference', 120);
            $table->timestamp('received_at');
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['distributor_business_id', 'payment_reference'], 'dist_retailer_receipt_reference_unique');
            $table->index(['retailer_link_id', 'currency_code', 'received_at'], 'dist_retailer_receipt_history_idx');
        });

        Schema::create('distributor_retailer_payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('receipt_id')->constrained('distributor_retailer_payment_receipts')->cascadeOnDelete();
            $table->foreignId('sales_order_id')->constrained('distributor_sales_orders')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->timestamps();
            $table->unique(['receipt_id', 'sales_order_id'], 'dist_retailer_payment_order_unique');
            $table->index(['sales_order_id'], 'dist_retailer_payment_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_retailer_payment_allocations');
        Schema::dropIfExists('distributor_retailer_payment_receipts');
    }
};

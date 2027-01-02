<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('distributor_retailers', function (Blueprint $table): void {
            $table->unsignedBigInteger('credit_limit_minor')->default(0)->after('status');
            $table->unsignedBigInteger('credit_used_minor')->default(0)->after('credit_limit_minor');
            $table->unsignedBigInteger('credit_reserved_minor')->default(0)->after('credit_used_minor');
            $table->char('credit_currency', 3)->default('USD')->after('credit_reserved_minor');
            $table->string('payment_terms', 40)->default('prepaid')->after('credit_currency');
        });

        Schema::create('distributor_sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('distributor_business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('retailer_link_id')->constrained('distributor_retailers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('order_number', 48)->unique();
            $table->char('currency_code', 3);
            $table->string('payment_type', 16)->default('prepaid');
            $table->string('status', 24)->default('draft');
            $table->unsignedBigInteger('subtotal_minor')->default(0);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->text('retailer_note')->nullable();
            $table->text('internal_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamps();
            $table->index(['distributor_business_id', 'status', 'created_at'], 'dso_business_status_created_idx');
            $table->index(['retailer_link_id', 'status']);
        });

        Schema::create('distributor_sales_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('distributor_sales_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('product_name', 180);
            $table->string('sku', 100)->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('line_total_minor');
            $table->timestamps();
            $table->index(['sales_order_id', 'product_id']);
        });

        Schema::create('distributor_retailer_credit_ledger', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('retailer_link_id')->constrained('distributor_retailers')->restrictOnDelete();
            $table->foreignId('sales_order_id')->nullable()->constrained('distributor_sales_orders')->restrictOnDelete();
            $table->string('entry_type', 24);
            $table->bigInteger('amount_minor');
            $table->unsignedBigInteger('balance_before_minor');
            $table->unsignedBigInteger('balance_after_minor');
            $table->char('currency_code', 3);
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['retailer_link_id', 'created_at'], 'drcl_retailer_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_retailer_credit_ledger');
        Schema::dropIfExists('distributor_sales_order_items');
        Schema::dropIfExists('distributor_sales_orders');
        Schema::table('distributor_retailers', function (Blueprint $table): void {
            $table->dropColumn(['credit_limit_minor', 'credit_used_minor', 'credit_reserved_minor', 'credit_currency', 'payment_terms']);
        });
    }
};

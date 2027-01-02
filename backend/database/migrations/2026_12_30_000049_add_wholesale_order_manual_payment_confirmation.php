<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('distributor_sales_orders', function (Blueprint $table): void {
            $table->string('payment_status', 24)->default('unpaid')->after('payment_type');
        });

        Schema::create('distributor_sales_order_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('distributor_sales_orders')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->string('payment_channel', 40);
            $table->string('payment_reference', 120);
            $table->string('confirmation_type', 24)->default('manual');
            $table->text('confirmation_note')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at');
            $table->timestamps();
            $table->unique(['sales_order_id']);
            $table->unique(['payment_channel', 'payment_reference'], 'dsop_channel_reference_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_sales_order_payments');
        Schema::table('distributor_sales_orders', function (Blueprint $table): void {
            $table->dropColumn('payment_status');
        });
    }
};

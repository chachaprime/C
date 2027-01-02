<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_store_credit_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('entry_type', 24);
            $table->bigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('description', 255);
            $table->string('idempotency_key', 128);
            $table->timestamps();
            $table->unique(['user_id', 'currency_code', 'idempotency_key'], 'customer_store_credit_idempotency_unique');
            $table->index(['user_id', 'currency_code', 'created_at'], 'customer_store_credit_user_currency_idx');
            $table->index(['order_id', 'entry_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_store_credit_transactions');
    }
};

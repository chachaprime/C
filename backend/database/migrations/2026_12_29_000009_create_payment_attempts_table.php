<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('provider_code', 64);
            $table->string('merchant_account_ref', 128);
            $table->string('environment', 16);
            $table->string('idempotency_key', 128);
            $table->string('provider_reference', 191)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('status', 32)->default('pending');
            $table->text('checkout_url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('provider_updated_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['order_id', 'idempotency_key'],
                'payment_attempts_order_idempotency_unique'
            );
            $table->unique(
                ['provider_code', 'merchant_account_ref', 'environment', 'provider_reference'],
                'payment_attempts_provider_reference_unique'
            );
            $table->index(['order_id', 'status'], 'payment_attempts_order_status_idx');
            $table->index(['provider_code', 'merchant_account_ref', 'status'], 'payment_attempts_provider_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_attempts');
    }
};

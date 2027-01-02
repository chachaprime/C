<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refund_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('refund_number', 64)->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_attempt_id')->constrained('payment_attempts')->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('status', 24)->default('requested');
            $table->string('idempotency_key', 128);
            $table->string('provider_refund_reference', 191)->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->text('reason')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('processed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['payment_attempt_id', 'idempotency_key'],
                'payment_refunds_attempt_idempotency_unique'
            );
            $table->unique(
                ['provider_refund_reference'],
                'payment_refunds_provider_reference_unique'
            );
            $table->index(['order_id', 'status'], 'payment_refunds_order_status_idx');
            $table->index(['payment_attempt_id', 'status'], 'payment_refunds_attempt_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refund_requests');
    }
};

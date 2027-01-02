<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_code', 64);
            $table->string('merchant_account_ref', 128);
            $table->string('provider_event_id', 191);
            $table->string('event_type', 120);
            $table->string('provider_reference', 191);
            $table->char('payload_sha256', 64);
            $table->string('payment_status', 32);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->boolean('signature_verified')->default(false);
            $table->string('processing_state', 24)->default('received');
            $table->timestamp('provider_occurred_at')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->timestamps();

            $table->unique(
                ['provider_code', 'merchant_account_ref', 'provider_event_id'],
                'payment_webhook_events_provider_account_event_unique'
            );
            $table->index(['processing_state', 'received_at'], 'payment_webhook_events_processing_idx');
            $table->index(['provider_code', 'provider_reference'], 'payment_webhook_events_transaction_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
    }
};

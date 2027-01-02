<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_payout_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_code', 64);
            $table->string('merchant_account_ref', 128);
            $table->string('environment', 16);
            $table->string('provider_event_id', 191);
            $table->string('event_type', 120);
            $table->string('payout_number', 40);
            $table->string('provider_reference', 191);
            $table->boolean('payout_succeeded');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('failure_code', 64)->nullable();
            $table->char('payload_sha256', 64);
            $table->boolean('signature_verified')->default(false);
            $table->string('processing_state', 24)->default('received');
            $table->timestamp('provider_occurred_at')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->string('processing_failure_code', 80)->nullable();
            $table->timestamps();

            $table->unique(
                ['provider_code', 'merchant_account_ref', 'environment', 'provider_event_id'],
                'seller_payout_webhook_identity_unique'
            );
            $table->index(['processing_state', 'received_at'], 'seller_payout_webhook_processing_idx');
            $table->index(['provider_code', 'provider_reference'], 'seller_payout_webhook_reference_idx');
            $table->index(['payout_number', 'currency_code'], 'seller_payout_webhook_payout_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_payout_webhook_events');
    }
};

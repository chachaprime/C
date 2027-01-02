<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_payout_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('payout_number', 40)->unique();
            $table->foreignId('wallet_account_id')->constrained('seller_wallet_accounts')->restrictOnDelete();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('status', 20)->default('requested');
            $table->string('idempotency_key', 128);
            $table->string('payout_method', 32)->nullable();
            $table->text('destination_reference')->nullable();
            $table->string('provider_reference', 191)->nullable()->unique();
            $table->string('failure_code', 64)->nullable();
            $table->text('reason')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['wallet_account_id', 'idempotency_key'], 'seller_payout_wallet_idempotency_unique');
            $table->index(['business_id', 'status', 'requested_at'], 'seller_payout_business_status_idx');
            $table->index(['wallet_account_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_payout_requests');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_settlement_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_code', 64);
            $table->string('merchant_account_ref', 128);
            $table->string('environment', 16);
            $table->char('currency_code', 3);
            $table->string('original_filename', 191);
            $table->char('file_sha256', 64);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedBigInteger('gross_total_minor')->default(0);
            $table->unsignedBigInteger('fee_total_minor')->default(0);
            $table->unsignedBigInteger('net_total_minor')->default(0);
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('review_count')->default(0);
            $table->timestamps();
            $table->unique(['provider_code', 'merchant_account_ref', 'environment', 'file_sha256'], 'provider_settlement_file_unique');
            $table->index(['provider_code', 'currency_code', 'created_at'], 'provider_settlement_batch_scope_idx');
        });

        Schema::create('provider_settlement_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->constrained('provider_settlement_batches')->cascadeOnDelete();
            $table->foreignId('payment_attempt_id')->nullable()->constrained('payment_attempts')->restrictOnDelete();
            $table->string('provider_reference', 191);
            $table->string('settlement_reference', 191)->nullable();
            $table->unsignedBigInteger('gross_amount_minor');
            $table->unsignedBigInteger('fee_amount_minor');
            $table->unsignedBigInteger('net_amount_minor');
            $table->char('currency_code', 3);
            $table->timestamp('settled_at')->nullable();
            $table->string('reconciliation_status', 32);
            $table->json('issues')->nullable();
            $table->timestamps();
            $table->unique(['batch_id', 'provider_reference'], 'provider_settlement_batch_reference_unique');
            $table->index(['reconciliation_status', 'currency_code'], 'provider_settlement_row_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_settlement_rows');
        Schema::dropIfExists('provider_settlement_batches');
    }
};
